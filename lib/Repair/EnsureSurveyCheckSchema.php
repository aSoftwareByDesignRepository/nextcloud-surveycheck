<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Repair;

use OCA\SurveyCheck\Db\SvcTableCatalog;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Post-migration invariant: every catalog table must exist. If one is missing
 * the step reports it loudly — it does NOT try to recreate schema (migrations
 * own schema; repair only verifies + reports).
 */
class EnsureSurveyCheckSchema implements IRepairStep
{
	/**
	 * Columns added since the previous release that must exist post-upgrade —
	 * a snapshot frozen at this release. Kept local so this upgrade-path class
	 * never depends on members of a class that may be loaded from an older
	 * release in the same PHP request.
	 */
	private const EXPECTED_COLUMNS = [
		'svc_response' => ['amend_hmac'],
		'svc_trigevent' => ['payload_json'],
		'svc_survey' => ['closed_at'],
	];

	public function __construct(
		private readonly IDBConnection $db,
		private readonly IConfig $config,
	) {
	}

	public function getName(): string
	{
		return 'Ensure SurveyCheck schema is complete';
	}

	public function run(IOutput $output): void
	{
		$missing = [];
		foreach (SvcTableCatalog::requiredTables() as $table) {
			if (!$this->db->tableExists($table)) {
				$missing[] = $table;
			}
		}
		if ($missing !== []) {
			$output->warning('SurveyCheck: missing tables: ' . implode(', ', $missing));
			return;
		}

		$schema = $this->db->createSchema();
		$prefix = $this->config->getSystemValueString('dbtableprefix', 'oc_');
		$missingCols = [];
		foreach (self::EXPECTED_COLUMNS as $table => $columns) {
			if (!$schema->hasTable($prefix . $table)) {
				continue;
			}
			$t = $schema->getTable($prefix . $table);
			foreach ($columns as $column) {
				if (!$t->hasColumn($column)) {
					$missingCols[] = $table . '.' . $column;
				}
			}
		}
		if ($missingCols !== []) {
			$output->warning('SurveyCheck: missing columns: ' . implode(', ', $missingCols));
			return;
		}

		$output->info('SurveyCheck: schema complete (' . count(SvcTableCatalog::requiredTables()) . ' tables)');
	}
}
