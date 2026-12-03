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
 * Keep fresh installs and upgraded installs on the same svc_survey schema.
 * Installations that already had closed_at before this migration existed did
 * not necessarily receive its retention lookup index.
 */
class Version1000Date20261203000000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('svc_survey')) {
			$table = $schema->getTable('svc_survey');
			if (!$table->hasColumn('closed_at')) {
				$table->addColumn('closed_at', 'datetime', ['notnull' => false]);
			}
			if (!$table->hasIndex('svc_survey_closed_idx')) {
				$table->addIndex(['closed_at'], 'svc_survey_closed_idx');
			}
		}
		return $schema;
	}
}
