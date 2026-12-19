<?php

declare(strict_types=1);

namespace OCA\SurveyCheck\Tests\Unit\Service;

use OCA\SurveyCheck\Exception\ValidationException;
use OCA\SurveyCheck\Service\QuestionTypeRegistry;
use OCA\SurveyCheck\Service\SanitizeService;
use PHPUnit\Framework\TestCase;

final class QuestionTypeRegistryTest extends TestCase
{
	private function registry(): QuestionTypeRegistry
	{
		return new QuestionTypeRegistry(new SanitizeService());
	}

	private function expectField(string $code): void
	{
		$this->expectException(ValidationException::class);
	}

	private const OPTIONS = ['options' => [
		['id' => 'o1', 'text' => 'A'],
		['id' => 'o2', 'text' => 'B'],
	]];

	// ── payload normalizers ─────────────────────────────────────────

	public function testUnknownTypeIsRejected(): void
	{
		$this->expectField('x');
		$this->registry()->normalizePayload('matrix', []);
	}

	public function testSingleRequiresOptions(): void
	{
		$this->expectException(ValidationException::class);
		$this->registry()->normalizePayload('single', []);
	}

	public function testSingleNormalizesRenderAndOtherFlag(): void
	{
		$out = $this->registry()->normalizePayload('single',
			self::OPTIONS + ['other_free_text' => true, 'render' => 'dropdown']);
		self::assertTrue($out['other_free_text']);
		self::assertSame('dropdown', $out['render']);
		$out = $this->registry()->normalizePayload('single', self::OPTIONS + ['render' => 'bogus']);
		self::assertSame('radio', $out['render']);
	}

	public function testOptionCountIsCapped(): void
	{
		$options = [];
		for ($i = 0; $i <= \OCA\SurveyCheck\Service\QuestionTypeRegistry::MAX_OPTIONS_PER_QUESTION; $i++) {
			$options[] = ['id' => 'o' . $i, 'text' => 'Option ' . $i];
		}
		$this->expectException(ValidationException::class);
		$this->registry()->normalizePayload('single', ['options' => $options]);
	}

	public function testLikertShapeIsCapped(): void
	{
		$rows = [];
		for ($i = 0; $i <= \OCA\SurveyCheck\Service\QuestionTypeRegistry::MAX_LIKERT_ROWS; $i++) {
			$rows[] = ['id' => 'r' . $i, 'text' => 'Row ' . $i];
		}
		$this->expectException(ValidationException::class);
		$this->registry()->normalizePayload('likert', [
			'rows' => $rows,
			'scale' => [['id' => 's0', 'text' => 'No'], ['id' => 's1', 'text' => 'Yes']],
		]);
	}

	public function testDuplicateOptionIdsAreRejected(): void
	{
		$this->expectException(ValidationException::class);
		$this->registry()->normalizePayload('single', ['options' => [
			['id' => 'o1', 'text' => 'A'], ['id' => 'o1', 'text' => 'B']]]);
	}

	public function testEmptyOptionTextIsRejected(): void
	{
		$this->expectException(ValidationException::class);
		$this->registry()->normalizePayload('single', ['options' => [
			['id' => 'o1', 'text' => '   ']]]);
	}

	public function testMultiClampsMaxAndRejectsBadBounds(): void
	{
		$out = $this->registry()->normalizePayload('multi',
			self::OPTIONS + ['min' => 0, 'max' => 99]);
		self::assertSame(2, $out['max']);
		$this->expectException(ValidationException::class);
		$this->registry()->normalizePayload('multi', self::OPTIONS + ['min' => 3]);
	}

	public function testRatingRejectsUnsupportedScale(): void
	{
		foreach ([4, 6, 11] as $max) {
			try {
				$this->registry()->normalizePayload('rating', ['min' => 1, 'max' => $max]);
				self::fail("max=$max accepted");
			} catch (ValidationException) {
			}
		}
		self::assertSame(10,
			$this->registry()->normalizePayload('rating', ['min' => 1, 'max' => 10])['max']);
	}

	public function testLikertRequiresRowsAndTwoScaleSteps(): void
	{
		$this->expectException(ValidationException::class);
		$this->registry()->normalizePayload('likert',
			['rows' => [['text' => 'r']], 'scale' => [['text' => 'one']]]);
	}

	// ── answer normalizers ──────────────────────────────────────────

	public function testSingleAnswerMustReferenceThePool(): void
	{
		$p = self::OPTIONS;
		self::assertSame(['option_id' => 'o2', 'v' => 1],
			$this->registry()->normalizeAnswer('single', ['option_id' => 'o2'], $p));
		$this->expectException(ValidationException::class);
		$this->registry()->normalizeAnswer('single', ['option_id' => 'nope'], $p);
	}

	public function testOtherTextRequiresTheFlag(): void
	{
		$this->expectException(ValidationException::class);
		$this->registry()->normalizeAnswer('single', ['other' => 'free'], self::OPTIONS);
	}

	public function testOtherTextBypassesOptionWhenAllowed(): void
	{
		$out = $this->registry()->normalizeAnswer('single',
			['other' => 'free'], self::OPTIONS + ['other_free_text' => true]);
		self::assertSame(['other' => 'free', 'v' => 1], $out);
	}

	public function testRatingOutOfRangeIsRejected(): void
	{
		$p = ['min' => 1, 'max' => 5];
		self::assertSame(['value' => 3, 'v' => 1],
			$this->registry()->normalizeAnswer('rating', ['value' => 3], $p));
		$this->expectException(ValidationException::class);
		$this->registry()->normalizeAnswer('rating', ['value' => 6], $p);
	}

	public function testNpsBoundsAreZeroToTen(): void
	{
		self::assertSame(['value' => 0, 'v' => 1],
			$this->registry()->normalizeAnswer('nps', ['value' => 0], []));
		$this->expectException(ValidationException::class);
		$this->registry()->normalizeAnswer('nps', ['value' => 11], []);
	}

	public function testConsentNormalizesAccepted(): void
	{
		self::assertSame(['accepted' => true, 'v' => 1],
			$this->registry()->normalizeAnswer('consent', ['accepted' => true], []));
	}

	public function testInfoTypeCannotBeAnswered(): void
	{
		$this->expectException(ValidationException::class);
		$this->registry()->normalizeAnswer('info', ['x' => 1], []);
	}

	public function testAnswerVersionMarkerIsAlwaysStamped(): void
	{
		$out = $this->registry()->normalizeAnswer('text_short', ['text' => 'hi'], ['max_len' => 10]);
		self::assertSame(1, $out['v']);
	}

	public function testSuggestChoiceSingleAcceptsExactlyOneApprovedOption(): void
	{
		$payload = ['suggest' => ['vote_mode' => 'single']];
		self::assertSame(['option_ids' => ['11'], 'v' => 1],
			$this->registry()->normalizeAnswer('suggest_choice',
				['option_ids' => ['11']], $payload, ['11', '12']));

		foreach ([
			'answer_required' => [],
			'exactly_one_required' => ['11', '12'],
		] as $code => $ids) {
			try {
				$this->registry()->normalizeAnswer('suggest_choice',
					['option_ids' => $ids], $payload, ['11', '12']);
				self::fail('expected ' . $code);
			} catch (ValidationException $e) {
				self::assertSame($code, $e->getErrorCode());
			}
		}
	}

	public function testSuggestChoiceMultiRequiresAtLeastOneApprovedOption(): void
	{
		$payload = ['suggest' => ['vote_mode' => 'multi']];
		self::assertSame(['option_ids' => ['11', '12'], 'v' => 1],
			$this->registry()->normalizeAnswer('suggest_choice',
				['option_ids' => ['11', '12', '11']], $payload, ['11', '12']));

		try {
			$this->registry()->normalizeAnswer('suggest_choice',
				['option_ids' => []], $payload, ['11', '12']);
			self::fail('expected answer_required');
		} catch (ValidationException $e) {
			self::assertSame('answer_required', $e->getErrorCode());
		}
		try {
			$this->registry()->normalizeAnswer('suggest_choice',
				['option_ids' => ['99']], $payload, ['11', '12']);
			self::fail('expected option_invalid');
		} catch (ValidationException $e) {
			self::assertSame('option_invalid', $e->getErrorCode());
		}
	}

	// ── aggregation ─────────────────────────────────────────────────

	public function testScheduleWinnerRespectsIfNeededHalfWeight(): void
	{
		$agg = $this->registry()->aggregate('suggest_schedule', [
			['votes' => ['a' => 'yes', 'b' => 'no']],
			['votes' => ['a' => 'no', 'b' => 'yes']],
			['votes' => ['b' => 'ifneeded']],
		], ['options' => [['id' => 'a'], ['id' => 'b']]]);
		self::assertSame('b', $agg['winner_option_id']); // b: 1.5 > a: 1.0
	}

	public function testScheduleTieBreakPrefersFewerNoThenEarlierSlot(): void
	{
		// a: yes+no → 1.0 w/ 1 no ; b: yes+ifneeded → 1.5 … craft a true tie:
		$agg = $this->registry()->aggregate('suggest_schedule', [
			['votes' => ['a' => 'yes', 'b' => 'ifneeded']],
			['votes' => ['a' => 'ifneeded', 'b' => 'yes']],
		], ['options' => [['id' => 'a'], ['id' => 'b']]]);
		// both 1.5, both 0 no → earliest position wins
		self::assertSame('a', $agg['winner_option_id']);
	}
}
