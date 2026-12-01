<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use OCA\SurveyCheck\AppInfo\Application;
use OCA\SurveyCheck\Db\ParticipationMapper;
use OCA\SurveyCheck\Db\SurveyMapper;
use OCA\SurveyCheck\Exception\DomainException;
use OCA\SurveyCheck\Service\SubmissionContext;
use OCA\SurveyCheck\Service\SubmissionService;

$input = json_decode((string)fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
$container = (new Application())->getContainer();
$db = $container->get(\OCP\IDBConnection::class);
if (in_array($db->getDatabaseProvider(), [\OCP\IDBConnection::PLATFORM_MYSQL, \OCP\IDBConnection::PLATFORM_MARIADB], true)) {
	$db->executeStatement('SET SESSION lock_wait_timeout = 5');
	$db->executeStatement('SET SESSION innodb_lock_wait_timeout = 5');
} elseif ($db->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_POSTGRES) {
	$db->executeStatement("SET lock_timeout = '5s'");
	$db->executeStatement("SET statement_timeout = '15s'");
}
$survey = $container->get(SurveyMapper::class)->find($input['survey_id']);
$p = $container->get(ParticipationMapper::class)->find($input['participation_id']);
if ($survey === null || $p === null) {
	throw new RuntimeException('Missing isolated test fixture.');
}
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
if (trim((string)fgets(STDIN)) !== 'SUBMIT') {
	throw new RuntimeException('Submission barrier was not released.');
}
try {
	$result = $container->get(SubmissionService::class)->submit($survey,
		[$input['question_id'] => ['value' => 8]], $input['idem_key'],
		new SubmissionContext(participation: $p, respondentKey: $p->getRespondentKey(), credentialHash: 'test-credential'));
	fwrite(STDOUT, json_encode(['status' => 'accepted'] + $result, JSON_THROW_ON_ERROR) . "\n");
} catch (DomainException $error) {
	fwrite(STDOUT, json_encode(['status' => 'rejected', 'error' => $error->errorCode], JSON_THROW_ON_ERROR) . "\n");
}
