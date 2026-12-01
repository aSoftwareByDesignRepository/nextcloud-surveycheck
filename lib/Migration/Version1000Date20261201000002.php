<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Retention needs the actual close instant, not the mutable updated_at or the
 * advertised closes_at deadline. Backfill existing closed/archived rows from
 * updated_at: for pre-existing rows that timestamp was the closest recorded
 * lifecycle transition and is preferable to restarting the retention clock.
 */
class Version1000Date20261201000002 extends SimpleMigrationStep
{
	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('svc_survey')) {
			$table = $schema->getTable('svc_survey');
			if (!$table->hasColumn('closed_at')) {
				$table->addColumn('closed_at', 'datetime', ['notnull' => false]);
				$table->addIndex(['closed_at'], 'svc_survey_closed_idx');
			}
		}
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update('svc_survey')
			->set('closed_at', $qb->createFunction('updated_at'))
			->where($qb->expr()->in('status', $qb->createNamedParameter(['closed', 'archived'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->isNull('closed_at'));
		$qb->executeStatement();
	}
}
