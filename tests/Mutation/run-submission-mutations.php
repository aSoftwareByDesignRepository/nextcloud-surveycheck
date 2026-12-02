<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$mutants = [
	'survey isolation removed' => ['(int)$survey->getId(), $ctx->credentialHash, $idemKey', '0, $ctx->credentialHash, $idemKey'],
	'credential isolation removed' => ['(int)$survey->getId(), $ctx->credentialHash, $idemKey', '(int)$survey->getId(), "shared", $idemKey'],
	'client key isolation removed' => ['(int)$survey->getId(), $ctx->credentialHash, $idemKey', '(int)$survey->getId(), $ctx->credentialHash, "shared"'],
	'rollback removed' => ['$this->db->rollBack();', ''],
	'concurrent receipt ignored' => ["\$this->idem->store(\$idemKey, 'submit', (int)\$response->getId());", ''],
	'unique conflict recovery removed' => ["\$idemKey !== null && \$idemKey !== '' && UniqueConflict::isUniqueConstraintViolation(\$e)", 'false'],
	'closed survey accepted' => ['$this->assertAccepting($survey, $now);', ''],
	'amendment increments turnout' => ['!$amended && $this->surveys->recordResponse', '$this->surveys->recordResponse'],
	'missing prior ballot accepted' => ['$amended && $priorLive === null', 'false'],
	'supersede conflict ignored' => ['$this->responses->markSuperseded((int)$priorLive->getId(), (int)$response->getId(), $deliveryStamp) !== 1', '$this->responses->markSuperseded((int)$priorLive->getId(), (int)$response->getId(), $deliveryStamp) === -1'],
	'changed privacy tier accepted' => ['$survey->getTier() !== $resolvedTier', 'false'],
	'stale survey settings accepted' => ['$this->applyUpdate($fresh, $fields, $actorUid)', '$this->applyUpdate($survey, $fields, $actorUid)', '/lib/Service/SurveyService.php'],
	'form boolean coercion removed' => ['$fields[$key] = $value;', '$fields[$key] = $fields[$key];', '/lib/Service/SurveyService.php'],
	'published questions rewritten' => ["\$fresh->getStatus() !== 'draft' || \$fresh->getResponseCount() > 0", 'false', '/lib/Service/SurveyService.php'],
	'email GET casts a vote' => ["\$approved = \$question->getType() === 'suggest_choice'", "\$this->submission->submit(\$survey, [], null, new SubmissionContext());\n\t\t\t\$approved = \$question->getType() === 'suggest_choice'", '/lib/Controller/PublicController.php'],
	'empty other text overrides selected answer' => ["\$v['other'] !== ''", 'true', '/lib/Service/QuestionTypeRegistry.php'],
	'quorum closes after commit' => ["\$this->maybeCloseOnQuorum(\$survey);\n\t\t\t\$this->db->commit();", "\$this->db->commit();\n\t\t\t\$this->maybeCloseOnQuorum(\$survey);"],
	'quorum close errors ignored' => ["\$error->errorCode !== 'state_conflict'\n\t\t\t\t\t|| \$this->surveys->find((int)\$fresh->getId())?->getStatus() !== 'closed'", 'false'],
	'anonymous server draft accepted' => ["\$survey->getTier() === 'anonymous'\n\t\t\t\t? null\n\t\t\t\t: \$this->drafts->findByKey", "\$survey->getTier() !== 'anonymous'\n\t\t\t\t? null\n\t\t\t\t: \$this->drafts->findByKey", '/lib/Controller/AnswerApiController.php'],
	'late autosave accepted' => ["\$fresh === null || \$fresh->getStatus() === 'answered' || \$fresh->getStatus() === 'declined'", "\$fresh === null", '/lib/Controller/AnswerApiController.php'],
	'privacy floor lowered' => ['if ($n < QuestionTypeRegistry::AGGREGATION_FLOOR)', 'if ($n < QuestionTypeRegistry::AGGREGATION_FLOOR - 1)', '/lib/Service/ResultsService.php'],
	'empty metadata counted as answers' => ['$data !== [] && !array_is_list($data)', 'is_array($v)', '/lib/Service/ResultsService.php'],
	'current response scope ignored' => ['!isset($current[$id])', 'false', '/lib/Service/ResultsService.php'],
	'answer grouping removed' => ['$values[$id] = $v;', '$values[] = $v;', '/lib/Service/ResultsService.php'],
];
$phpunit = escapeshellarg($root . '/vendor/bin/phpunit');
$test = '--filter ' . escapeshellarg('SubmissionServiceTest|SurveyServiceQuestionsTest|GuestCredentialTest|ResultsServiceTest|AnswerDraftPrivacyTest') . ' '
	. escapeshellarg($root . '/tests');
$php = escapeshellarg(PHP_BINARY);
$run = static function (string $bootstrap) use ($php, $phpunit, $test, $root): int {
	passthru("$php $phpunit -c " . escapeshellarg($root . '/phpunit.xml') . ' --do-not-cache-result --bootstrap '
		. escapeshellarg($bootstrap) . " $test", $status);
	return $status;
};
if ($run($root . '/tests/bootstrap.php') !== 0) {
	fwrite(STDERR, "Baseline failed; mutation results would be invalid.\n");
	exit(1);
}
$killed = 0;
foreach ($mutants as $name => $mutation) {
	[$needle, $replacement] = $mutation;
	$source = file_get_contents($root . ($mutation[2] ?? '/lib/Service/SubmissionService.php'));
	if (substr_count($source, $needle) !== 1) {
		throw new RuntimeException("Mutation anchor drift: $name");
	}
	$mutant = tempnam(sys_get_temp_dir(), 'svc-mutant-');
	$bootstrap = tempnam(sys_get_temp_dir(), 'svc-bootstrap-');
	try {
		file_put_contents($mutant, str_replace($needle, $replacement, $source));
		file_put_contents($bootstrap, '<?php require ' . var_export($root . '/tests/bootstrap.php', true)
			. '; require ' . var_export($mutant, true) . ';');
		$status = $run($bootstrap);
		if ($status !== 1) {
			throw new RuntimeException("Mutant survived or failed to execute (exit $status): $name");
		}
		$killed++;
		fwrite(STDOUT, "KILLED: $name\n");
	} finally {
		unlink($bootstrap);
		unlink($mutant);
	}
}
fwrite(STDOUT, "$killed/" . count($mutants) . " targeted submission mutants killed.\n");
