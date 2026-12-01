<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * NH-11 NC Forms coexistence import — reads `forms_v2_*` tables read-only,
 * maps question types where the §10.2 contract has an equivalent, and drops
 * incompatibles with an explicit report line. The dry-run walks the exact
 * same pipeline and writes nothing.
 *
 * Forms type map (Nextcloud forms_v2 schema):
 *   short → text_short          unique → single (radio)
 *   long → text_long            dropdown → single (render=dropdown)
 *   multiple → multi            date / datetime → date (include_time)
 *   file → dropped (incompatible — §10.2 rule e assigns file answers to NH-05)
 */
class FormsImportService
{
	private const TYPE_MAP = [
		'short' => ['type' => 'text_short', 'payload' => ['max_len' => 500]],
		'long' => ['type' => 'text_long', 'payload' => ['max_len' => 5000]],
		'unique' => ['type' => 'single', 'options' => true],
		'multiple' => ['type' => 'multi', 'options' => true],
		'dropdown' => ['type' => 'single', 'options' => true, 'render' => 'dropdown'],
		'date' => ['type' => 'date', 'payload' => ['include_time' => false]],
		'datetime' => ['type' => 'date', 'payload' => ['include_time' => true]],
	];

	public function __construct(
		private readonly IDBConnection $db,
		private readonly SurveyService $surveys,
		private readonly SanitizeService $sanitize,
	) {
	}

	public function formsPresent(): bool
	{
		return $this->db->tableExists('forms_v2_forms')
			&& $this->db->tableExists('forms_v2_questions')
			&& $this->db->tableExists('forms_v2_options');
	}

	/**
	 * @return list<array{form_id:int, title:string, skipped:string, questions:int, dropped:int}>
	 */
	public function plan(): array
	{
		$out = [];
		foreach ($this->listForms() as $form) {
			[$defs, $dropped] = $this->questionDefs((int)$form['id']);
			$skip = '';
			if (in_array($form['state'] ?? 0, [1, 2], true)) {
				$skip = 'archived/expired form';
			} elseif ($defs === []) {
				$skip = 'no importable questions';
			}
			$out[] = [
				'form_id' => (int)$form['id'],
				'title' => (string)$form['title'],
				'skipped' => $skip,
				'questions' => count($defs),
				'dropped' => $dropped,
			];
		}
		return $out;
	}

	/**
	 * Import one form → new draft survey (never touches the forms tables).
	 *
	 * @return array{survey_id:int, questions:int, dropped:int}
	 */
	public function import(int $formId): array
	{
		$form = null;
		foreach ($this->listForms() as $f) {
			if ((int)$f['id'] === $formId) { $form = $f; break; }
		}
		if ($form === null) {
			throw new DoesNotExistException('form ' . $formId);
		}
		[$defs, $dropped] = $this->questionDefs($formId);
		$survey = $this->surveys->create(
			(string)$form['owner_id'],
			$this->sanitize->title((string)$form['title']) !== ''
				? (string)$form['title'] : 'Imported form ' . $formId,
			(string)($form['description'] ?? '') !== '' ? (string)$form['description'] : null);
		if (($form['is_anonymous'] ?? 0) === 1) {
			$survey = $this->surveys->update($survey, ['tier' => 'anonymous'], (string)$form['owner_id']);
		}
		if ($defs !== []) {
			$survey = $this->surveys->saveQuestions($survey, $defs, (string)$form['owner_id']);
		}
		return ['survey_id' => (int)$survey->getId(), 'questions' => count($defs), 'dropped' => $dropped];
	}

	/** @return list<array<string,mixed>> */
	private function listForms(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'owner_id', 'title', 'description', 'is_anonymous', 'state')
			->from('forms_v2_forms')
			->orderBy('id', 'ASC');
		return $qb->executeQuery()->fetchAll();
	}

	/**
	 * @return array{0:list<array<string,mixed>>, 1:int} defs + dropped count
	 */
	private function questionDefs(int $formId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'order', 'type', 'text', 'is_required', 'description')
			->from('forms_v2_questions')
			->where($qb->expr()->eq('form_id', $qb->createNamedParameter($formId, IQueryBuilder::PARAM_INT)))
			->orderBy('order', 'ASC');
		$defs = [];
		$dropped = 0;
		foreach ($qb->executeQuery()->fetchAll() as $q) {
			$map = self::TYPE_MAP[(string)$q['type']] ?? null;
			if ($map === null) {
				$dropped++;
				continue;
			}
			$payload = $map['payload'] ?? [];
			if (!empty($map['options'])) {
				$options = [];
				foreach ($this->optionsFor((int)$q['id']) as $i => $text) {
					$options[] = ['id' => 'o' . $i, 'text' => $text];
				}
				if ($options === []) {
					$dropped++;
					continue;
				}
				$payload['options'] = $options;
				if ($map['type'] === 'multi') {
					$payload['min'] = 0;
					$payload['max'] = count($options);
				}
				if (!empty($map['render'])) {
					$payload['render'] = $map['render'];
				}
			}
			$defs[] = [
				'type' => $map['type'],
				'title' => (string)$q['text'],
				'help_text' => (string)($q['description'] ?? '') !== '' ? (string)$q['description'] : null,
				'required' => (int)$q['is_required'] === 1,
				'payload' => $payload,
			];
		}
		return [$defs, $dropped];
	}

	/** @return list<string> */
	private function optionsFor(int $questionId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('text')
			->from('forms_v2_options')
			->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		$out = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$t = trim((string)$row['text']);
			if ($t !== '') { $out[] = $t; }
		}
		return $out;
	}
}
