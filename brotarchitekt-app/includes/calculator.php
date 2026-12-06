<?php
declare(strict_types=1);

class Calculator {

	/** Spielraum: Brot darf hoechstens so viel nach Ablauf des Zeitbudgets aus dem Ofen kommen. */
	public const BUDGET_TOLERANCE_MIN = 30;
	public const MIN_BUDGET_H = 4;
	public const MAX_BUDGET_H = 48;

	/**
	 * Berechnet das Rezept. Passt es mit der laengsten Sauerteig-Fuehrung nicht ins Zeitbudget,
	 * wird die naechstkuerzere Fuehrung gewaehlt (12h → 8h → 4h).
	 */
	public function calculate(array $input): array {
		$recipe = $this->calculate_once($input, $ctx);
		while (!$recipe['feasibility']['fits'] && ($plan = $ctx->sourdough_plan()) !== null) {
			if ($plan['type'] === 'two_stage') {
				$input['_noTwoStage'] = true;
			} elseif ($plan['type'] === 'single' && $plan['minutes'] > 240) {
				$input['_stMaxMinutes'] = $plan['minutes'] - 1;
			} else {
				break;
			}
			$recipe = $this->calculate_once($input, $ctx);
		}
		return $recipe;
	}

	/**
	 * Kleinstes ganzzahliges Zeitbudget (h), bei dem diese Auswahl ins Budget passt; null = keins bis 48h.
	 */
	public function min_budget(array $input): ?int {
		for ($h = self::MIN_BUDGET_H; $h <= self::MAX_BUDGET_H; $h++) {
			$input['timeBudget'] = $h;
			if ($this->calculate($input)['feasibility']['fits']) return $h;
		}
		return null;
	}

	private function calculate_once(array $input, ?RecipeContext &$ctx = null): array {
		$ctx = new RecipeContext($input);

		(new LeavenCalculator())->compute($ctx);
		(new FlourCalculator())->compute($ctx);

		$ingredients_builder = new IngredientsBuilder();
		$ingredients = $ingredients_builder->build($ctx);
		$timeline = (new TimelineBuilder())->build($ctx);
		$baking = new BakingProfile();

		return array(
			'name'        => $this->get_recipe_name($ctx),
			'meta'        => $this->get_recipe_meta($ctx, $ingredients),
			'teaser'      => array('ta' => $ctx->ta, 'weight' => self::dough_weight($ingredients)),
			'ingredients' => $ingredients,
			'timeline'    => $timeline,
			'baking'      => $baking->get_instructions($ctx),
			'warnings'    => $this->get_warnings($ctx),
			'feasibility' => self::feasibility($ctx, $timeline),
			'debug'       => array(
				'input'     => $ctx->get_input_summary(),
				'decisions' => $ctx->decisions,
			),
		);
	}

	/** Passt der Zeitplan ins Budget? Massgeblich ist das Ende des Backens. */
	private static function feasibility(RecipeContext $ctx, array $timeline): array {
		$bake_end = 0;
		foreach ($timeline as $s) {
			if ($s['label'] === Lang::get('tl_bake')) $bake_end = $s['time'] + $s['duration'] * 60;
		}
		$budget = (int) $ctx->input['timeBudget'] * 3600;
		return array(
			'fits'      => $bake_end <= $budget + self::BUDGET_TOLERANCE_MIN * 60,
			'end_hours' => round($bake_end / 3600, 2),
		);
	}

	private function get_recipe_name(RecipeContext $ctx): string {
		$h = (int) $ctx->input['timeBudget'];
		$speed = '';
		if ($h < 8) $speed = Lang::get('recipe_fast');
		elseif ($h > 16) $speed = Lang::get('recipe_slow');

		$main = array_filter((array) $ctx->input['mainFlours']);
		$flour_names = array();
		$flours_js = BrotarchitektData::get_flours_for_js();
		foreach ($main as $id) {
			foreach ($flours_js as $f) {
				if ($f['id'] === $id) { $flour_names[] = $f['label']; break; }
			}
		}

		$flour_part = count($flour_names) === 1
			? preg_replace('/\s+\d+$/', '', $flour_names[0])
			: Lang::get('recipe_mixed');

		$name = trim($speed . ' ' . $flour_part . Lang::get('recipe_bread_suffix'));

		$extras = (array) $ctx->input['extras'];
		if (!empty($extras)) {
			$extra_names = array();
			foreach (BrotarchitektData::get_extras() as $key => $data) {
				if (in_array($key, $extras, true)) $extra_names[] = $data['name'];
			}
			$name .= ' ' . Lang::get('recipe_with') . ' ' . implode(' ' . Lang::get('recipe_and') . ' ', $extra_names);
		}
		return $name;
	}

	/** Teiggewicht = Summe aller Zutaten. */
	private static function dough_weight(array $ingredients): int {
		$sum = 0.0;
		foreach ($ingredients as $g) foreach ($g['items'] as $it) $sum += (float) $it['amount'];
		return (int) round($sum);
	}

	private function get_recipe_meta(RecipeContext $ctx, array $ingredients): array {
		$back_labels = array(
			'pot'   => Lang::get('method_pot_short'),
			'stone' => Lang::get('method_stone_short'),
			'steel' => Lang::get('method_steel_short'),
			'tray'  => Lang::get('method_tray_short'),
		);
		$back = $ctx->input['backMethod'];
		return array(
			'level'  => $ctx->level_info['label'],
			'time'   => $ctx->input['timeBudget'] . ' h',
			'back'   => $back_labels[$back] ?? $back,
			'ta'     => $ctx->ta,
			'weight' => self::dough_weight($ingredients),
		);
	}

	private function get_warnings(RecipeContext $ctx): array {
		$w = array();
		if ((int) $ctx->input['timeBudget'] < 8 && $ctx->input['leavening'] !== 'yeast') {
			$w[] = Lang::get('warn_sourdough_ready');
		}
		if ($ctx->cold_skipped) {
			$w[] = Lang::get('warn_cold_skipped');
		}
		if ($ctx->rye_share >= 75) {
			$w[] = Lang::get('warn_rye_rest');
		}
		return $w;
	}
}
