<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Command;

use OCA\SurveyCheck\Service\FormsImportService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `occ surveycheck:import-forms` (NH-11) — migrate Nextcloud Forms surveys
 * into SurveyCheck drafts. Reads `forms_v2_*` read-only; never deletes the
 * source form. Dry-run (default) walks the identical pipeline and prints
 * what would happen, including dropped incompatible questions.
 */
class ImportFormsCommand extends Command
{
	public function __construct(
		private readonly FormsImportService $importer,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('surveycheck:import-forms')
			->setDescription('Import Nextcloud Forms surveys into SurveyCheck drafts (read-only on forms_* tables).')
			->addOption('form-id', null, InputOption::VALUE_REQUIRED, 'Import only this forms_v2_forms id')
			->addOption('apply', null, InputOption::VALUE_NONE, 'Actually create surveys (default is a dry-run report)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		if (!$this->importer->formsPresent()) {
			$io->warning('No forms_v2_* tables found — the Forms app is not installed.');
			return Command::SUCCESS;
		}
		$plan = $this->importer->plan();
		$only = $input->getOption('form-id');
		if ($only !== null) {
			$plan = array_values(array_filter($plan,
				static fn (array $r): bool => $r['form_id'] === (int)$only));
			if ($plan === []) {
				$io->error('No form with id ' . (int)$only . '.');
				return Command::FAILURE;
			}
		}
		$apply = (bool)$input->getOption('apply');
		foreach ($plan as $row) {
			$label = sprintf('form %d "%s"', $row['form_id'], $row['title']);
			if ($row['skipped'] !== '') {
				$io->writeln(sprintf('  skip  %s — %s', $label, $row['skipped']));
				continue;
			}
			if (!$apply) {
				$io->writeln(sprintf('  plan  %s — %d questions%s',
					$label, $row['questions'],
					$row['dropped'] > 0 ? sprintf(' (%d incompatible dropped)', $row['dropped']) : ''));
				continue;
			}
			try {
				$res = $this->importer->import($row['form_id']);
				$io->writeln(sprintf('  done  %s → survey %d (%d questions%s)',
					$label, $res['survey_id'], $res['questions'],
					$res['dropped'] > 0 ? sprintf(', %d dropped)', $res['dropped']) : ')'));
			} catch (\Throwable $e) {
				$io->writeln(sprintf('  fail  %s — %s', $label, $e->getMessage()));
			}
		}
		if (!$apply) {
			$io->note('Dry run — pass --apply to create the surveys.');
		}
		return Command::SUCCESS;
	}
}
