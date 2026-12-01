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
 * Anonymous-tier hardening (NN-01/NN-06): exact response timestamps are a
 * participation/response correlation oracle, and pre-1.0.2 amend handles were
 * derived from enumerable delivery credentials. Existing anonymous rows lose
 * both. New anonymous amendments use respondent-held high-entropy keys.
 */
class Version1000Date20261201000001 extends SimpleMigrationStep
{
	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('svc_response')) {
			$table = $schema->getTable('svc_response');
			if ($table->hasColumn('submitted_at')) {
				$table->changeColumn('submitted_at', ['notnull' => false]);
			}
		}
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void
	{
		$select = $this->db->getQueryBuilder();
		$select->select('id')
			->from('svc_survey')
			->where($select->expr()->eq('tier', $select->createNamedParameter('anonymous')));
		$result = $select->executeQuery();
		$surveyIds = [];
		while ($row = $result->fetch()) {
			$surveyIds[] = (int)$row['id'];
		}
		$result->closeCursor();
		foreach (array_chunk($surveyIds, 500) as $chunk) {
			$update = $this->db->getQueryBuilder();
			$update->update('svc_response')
				->set('amend_hmac', $update->createNamedParameter(null))
				->set('submitted_at', $update->createNamedParameter(null))
				->where($update->expr()->in('survey_id', $update->createNamedParameter($chunk, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
			$update->executeStatement();
		}
		$output->info('Anonymous SurveyCheck responses scrubbed of legacy correlation handles and exact timestamps.');
	}
}
