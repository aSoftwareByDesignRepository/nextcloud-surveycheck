<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Middleware;

use OCA\SurveyCheck\Controller\PublicController;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;

/**
 * Guests get no cookies — the channel spec forbids identifying state on
 * the anonymous surface (NN-class: a session cookie on a ballot page is
 * a fingerprint). Token-scoped flows carry their credentials in the URL
 * and the single-use form token, so stripping the session costs nothing.
 */
final class PublicCookieFreeMiddleware extends Middleware
{
	public function afterController($controller, $methodName, Response $response): Response
	{
		if ($controller instanceof PublicController) {
			$response->setCookies([]);
			if (!headers_sent()) {
				header_remove('Set-Cookie');
			}
		}
		return $response;
	}
}
