<?php
/**
 * App-owned shell context for page-start.php.
 *
 * The synced check-shell navigation renders the family Help footer when
 * footerPartial is provided. Controllers do not need to repeat this wiring on
 * every page; the canonical partial is self-contained and constructs its own
 * feedback links when no service object was injected.
 *
 * @var array $_
 */
if (empty($_['footerPartial'])) {
	$_['footerPartial'] = __DIR__ . '/feedback-nav-footer.php';
}
