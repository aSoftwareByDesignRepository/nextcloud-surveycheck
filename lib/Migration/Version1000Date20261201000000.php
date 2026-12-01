<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Adds svc_trigevent.payload_json — the trigger feature was dead on arrival:
 * TriggerService wrote payload/fire-at fields the schema never had, so every
 * ingest fataled. Audience resolvers need the event payload at fire time
 * (e.g. ticket id → reporter), so the column must exist.
 */
class Version1000Date20261201000000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('svc_trigevent')) {
			$t = $schema->getTable('svc_trigevent');
			if (!$t->hasColumn('payload_json')) {
				// Nullable for portability across existing rows; the service
				// always writes it and tolerates null as an empty payload.
				$t->addColumn('payload_json', 'text', ['notnull' => false]);
			}
		}

		return $schema;
	}
}
