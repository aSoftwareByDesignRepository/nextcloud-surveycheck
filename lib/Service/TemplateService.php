<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SurveyCheck\Service;

use OCA\SurveyCheck\Exception\ValidationException;

/**
 * Seeded survey templates (US-019).
 *
 * The catalog is static and code-owned — it is the product's starter
 * library, not user data. `defs()` returns question definitions in exactly
 * the shape `SurveyService::saveQuestions()` validates, so every seeded
 * draft travels the same validation/normalization path as author input.
 */
class TemplateService
{
	/**
	 * @return list<array{key:string, name:string, questions:int}>
	 */
	public function catalog(): array
	{
		$out = [];
		foreach ($this->all() as $key => $def) {
			$out[] = ['key' => $key, 'name' => $def['name'], 'questions' => count($def['questions'])];
		}
		return $out;
	}

	/**
	 * @return array{title:string, questions:list<array<string,mixed>>}
	 */
	public function defs(string $key): array
	{
		$all = $this->all();
		if (!isset($all[$key])) {
			throw ValidationException::field('template_key', 'unknown_template');
		}
		return ['title' => $all[$key]['title'], 'questions' => $all[$key]['questions']];
	}

	/** @return array<string,array{name:string,title:string,questions:list<array<string,mixed>>}> */
	private function all(): array
	{
		return [
			'enps' => [
				'name' => 'Employee NPS (eNPS)',
				'title' => 'Employee Net Promoter Score',
				'questions' => [
					['type' => 'nps', 'required' => true,
						'title' => 'How likely are you to recommend our company as a place to work?',
						'payload' => ['labels' => ['detractor' => 'Not likely at all', 'promoter' => 'Very likely']]],
					['type' => 'text_long', 'required' => true,
						'title' => 'What is the main reason for your score?',
						'payload' => ['max_len' => 5000]],
				],
			],
			'csat' => [
				'name' => 'Customer satisfaction (CSAT)',
				'title' => 'Customer satisfaction survey',
				'questions' => [
					['type' => 'rating', 'required' => true,
						'title' => 'How satisfied are you with our service overall?',
						'payload' => ['min' => 1, 'max' => 5, 'render' => 'stars',
							'labels' => ['low' => 'Very dissatisfied', 'high' => 'Very satisfied']]],
					['type' => 'text_long', 'required' => false,
						'title' => 'What could we do better?',
						'payload' => ['max_len' => 5000]],
				],
			],
			'nps' => [
				'name' => 'Net Promoter Score (NPS)',
				'title' => 'Net Promoter Score',
				'questions' => [
					['type' => 'nps', 'required' => true,
						'title' => 'How likely are you to recommend us to a friend or colleague?',
						'payload' => ['labels' => ['detractor' => 'Not likely at all', 'promoter' => 'Very likely']]],
					['type' => 'text_long', 'required' => false,
						'title' => 'What is the main reason for your score?',
						'payload' => ['max_len' => 5000]],
				],
			],
			'event-feedback' => [
				'name' => 'Event feedback',
				'title' => 'Event feedback',
				'questions' => [
					['type' => 'rating', 'required' => true,
						'title' => 'How would you rate the event overall?',
						'payload' => ['min' => 1, 'max' => 5, 'render' => 'stars',
							'labels' => ['low' => 'Poor', 'high' => 'Excellent']]],
					['type' => 'single', 'required' => true,
						'title' => 'Would you attend a similar event again?',
						'payload' => ['options' => [
							['id' => 'yes', 'text' => 'Yes'],
							['id' => 'maybe', 'text' => 'Maybe'],
							['id' => 'no', 'text' => 'No'],
						]]],
					['type' => 'text_short', 'required' => false,
						'title' => 'What was your highlight?',
						'payload' => ['max_len' => 500]],
					['type' => 'text_long', 'required' => false,
						'title' => 'What should we improve next time?',
						'payload' => ['max_len' => 5000]],
				],
			],
			'onboarding-pulse' => [
				'name' => 'Onboarding pulse',
				'title' => 'Onboarding pulse check',
				'questions' => [
					['type' => 'rating', 'required' => true,
						'title' => 'How would you rate your onboarding experience?',
						'payload' => ['min' => 1, 'max' => 5, 'render' => 'stars',
							'labels' => ['low' => 'Poor', 'high' => 'Excellent']]],
					['type' => 'multi', 'required' => false,
						'title' => 'What helped you most in your first weeks?',
						'payload' => ['options' => [
							['id' => 'buddy', 'text' => 'Buddy or mentor'],
							['id' => 'docs', 'text' => 'Documentation and guides'],
							['id' => 'team', 'text' => 'Team support'],
							['id' => 'training', 'text' => 'Training sessions'],
						], 'min' => 0, 'max' => 4]],
					['type' => 'text_long', 'required' => false,
						'title' => 'What was unclear or missing?',
						'payload' => ['max_len' => 5000]],
				],
			],
			'exit' => [
				'name' => 'Exit survey',
				'title' => 'Exit survey',
				'questions' => [
					['type' => 'single', 'required' => true,
						'title' => 'What is the main reason for your departure?',
						'payload' => ['options' => [
							['id' => 'career', 'text' => 'Career opportunity elsewhere'],
							['id' => 'pay', 'text' => 'Compensation and benefits'],
							['id' => 'management', 'text' => 'Management or leadership'],
							['id' => 'worklife', 'text' => 'Work-life balance'],
							['id' => 'relocation', 'text' => 'Relocation or personal reasons'],
						], 'other_free_text' => true]],
					['type' => 'rating', 'required' => true,
						'title' => 'How would you rate your overall experience here?',
						'payload' => ['min' => 1, 'max' => 5, 'render' => 'numbers',
							'labels' => ['low' => 'Poor', 'high' => 'Excellent']]],
					['type' => 'text_long', 'required' => false,
						'title' => 'What could we have done better?',
						'payload' => ['max_len' => 5000]],
				],
			],
			'scheduling-poll' => [
				'name' => 'Scheduling poll',
				'title' => 'Scheduling poll',
				'questions' => [
					['type' => 'info', 'required' => false,
						'title' => '',
						'payload' => ['markdown' => 'Mark **Yes**, **If needed** or **No** for every proposed date. Suggest another time below if none fits.']],
					['type' => 'suggest_schedule', 'required' => true,
						'title' => 'When works best for you?',
						'payload' => ['suggest' => ['who' => 'internal', 'moderation' => 'post', 'seed_options' => []]]],
				],
			],
			'suggestion-box' => [
				'name' => 'Suggestion box (Ideenbox)',
				'title' => 'Suggestion box',
				'questions' => [
					['type' => 'info', 'required' => false,
						'title' => '',
						'payload' => ['markdown' => 'Vote on the ideas below or suggest your own. New suggestions are moderated.']],
					['type' => 'suggest_choice', 'required' => true,
						'title' => 'Which improvements should we prioritize?',
						'payload' => ['suggest' => ['who' => 'internal', 'moderation' => 'post', 'vote_mode' => 'single', 'seed_options' => []]]],
				],
			],
		];
	}
}
