<?php
declare(strict_types=1);
/** @var \OCP\IL10N $l */
// guestcss:ok deliberate 'blank' settings-redirect stub — one link, no chrome
?>
<p><a href="<?php p(\OCP\Server::get(\OCP\IURLGenerator::class)->linkToRoute('surveycheck.page.settingsIndex')); ?>"><?php p($l->t('Open SurveyCheck settings')); ?></a></p>
