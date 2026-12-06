<?php
declare(strict_types=1);

class TimelineBuilder {

	private RecipeContext $ctx;
	private BakingProfile $baking;
	private array $steps = [];
	private int $t;
	private int $dough_start = 0;

	public function build(RecipeContext $ctx): array {
		$this->ctx = $ctx;
		$this->baking = new BakingProfile();
		$this->steps = array();
		$this->t = 0;

		$from_fridge = !empty($ctx->input['bakeFromFridge']);
		$time_budget_h = (int) $ctx->input['timeBudget'];

		$ctx->log('Timeline', Lang::get('summary_time'), $time_budget_h . 'h gesamt (inkl. ST-Vorbereitung, ohne Vorstufen mit Minuszeit)');

		$has_st_step = $this->add_sourdough_steps();
		$this->add_pre_doughs($has_st_step);
		$this->dough_start = $this->t;
		$this->add_fermentolyse();
		$this->add_kneading();
		$sf_minutes = $this->add_stretch_fold();

		$stockgare_total = $this->compute_stockgare_minutes();

		$ctx->log('Timeline', 'F.3: Stretch & Fold', 'S&F ' . $sf_minutes . ' min verbraucht');
		$ctx->log('Timeline', 'F.4: ' . Lang::get('tl_stockgare') . ' gesamt', $stockgare_total . ' min (davon S&F ' . $sf_minutes . ' min, Rest ' . max(0, $stockgare_total - $sf_minutes) . ' min)');

		// Kalte Gare nur, wenn mindestens COLD_MIN_H Stunden ins Budget passen; sonst warm fuehren.
		$cold_done = false;
		if ($ctx->uses_fridge && !$from_fridge) {
			$ctx->log('Timeline', 'F.6: Gaervariante', 'Kalte Stockgare (Normal)');
			$cold_done = $this->build_cold_stock($time_budget_h);
		} elseif ($ctx->uses_fridge && $from_fridge) {
			$ctx->log('Timeline', 'F.6: Gaervariante', 'Kalte Stueckgare (Direkt)');
			$cold_done = $this->build_cold_proof($stockgare_total, $sf_minutes, $time_budget_h);
		}
		if ($ctx->uses_fridge && !$cold_done) {
			$ctx->cold_skipped = true;
			$ctx->log('Timeline', 'F.6: Gaervariante', 'Kalte Gare passt nicht ins Zeitbudget (< ' . self::COLD_MIN_H . 'h) → warm');
			$this->build_warm_only($stockgare_total, $sf_minutes);
		} elseif (!$ctx->uses_fridge) {
			$ctx->log('Timeline', 'F.6: Gaervariante', 'Warm only');
			$this->build_warm_only($stockgare_total, $sf_minutes);
		}

		$this->add_baking();

		foreach ($this->steps as &$s) {
			$s['time_formatted'] = self::format_clock((int) $s['time']);
			$s['duration_formatted'] = self::format_duration((int) $s['duration']);
		}
		unset($s);
		return $this->steps;
	}

	/** Uhrzeit relativ zum Start, auch negativ (Vorstufen vor 0:00). */
	public static function format_clock(int $sec): string {
		$sign = $sec < 0 ? '-' : '';
		$min = intdiv(abs($sec), 60);
		return sprintf('%s%d:%02d', $sign, intdiv($min, 60), $min % 60);
	}

	public static function format_duration(int $min): string {
		if ($min < 60) return $min . ' min';
		return intdiv($min, 60) . ' h' . ($min % 60 ? ' ' . ($min % 60) . ' min' : '');
	}

	/** @return bool true, wenn ein Sauerteig-Schritt Zeit braucht (nicht aktiv). */
	private function add_sourdough_steps(): bool {
		$ctx = $this->ctx;
		$plan = $ctx->sourdough_plan();
		$time_budget_h = (int) $ctx->input['timeBudget'];

		if ($plan === null) return false;
		if ($plan['type'] === 'ready') { $ctx->log('Timeline', 'C.6: ST bereit', Lang::get('tl_sourdough_ready')); return false; }

		// Inaktiver Sauerteig wird EINMAL aufgefrischt; diese Auffrischung ist zugleich
		// der Sauerteig fuer den Teig (C.2, C.4, C.6). Zweistufig nur nach C.3.
		$flour = $ctx->sourdough_flour_label;
		if ($plan['type'] === 'two_stage') {
			$this->step(Lang::get('tl_sourdough_stage1'), 960, Lang::get('tl_sourdough_stage1_desc', $flour));
			$this->step(Lang::get('tl_sourdough_stage2'), 240, Lang::get('tl_sourdough_stage2_desc', $flour), false);
			$ctx->log('Timeline', 'C.3: Zweistufiger Roggensauer', 'Stufe 1 16h (1:10:10) + Stufe 2 4h (1:1:1,2)');
			return true;
		}

		$ratio = RecipeContext::ratio_label($plan['ratio']);
		$hours = intdiv($plan['minutes'], 60);
		$this->step(Lang::get('tl_sourdough_set'), $plan['minutes'], Lang::get('tl_sourdough_set_desc', $flour, $ratio, $hours), false);
		$ctx->log('Timeline', 'C.6: ST-Auffrischung', $time_budget_h . 'h → eine Stufe ' . $ratio . ', ' . $hours . 'h');
		return true;
	}

	/**
	 * Bruehstueck und Kochstueck werden immer zusammen angesetzt.
	 * Mit Sauerteig-Schritt laufen sie parallel dazu. Ohne Sauerteig bekommen sie eine
	 * Minuszeit (-2:00): sie stehen vor dem eigentlichen Start und zaehlen nicht zum Zeitbudget.
	 */
	private function add_pre_doughs(bool $has_st_step): void {
		$ctx = $this->ctx;
		$items = array();
		if (!empty($ctx->input['extras']) && $ctx->bruehstueck_available) {
			$items[] = array(Lang::get('tl_bruehstueck'), Lang::get('tl_bruehstueck_desc'));
		}
		if ($ctx->has_kochstueck) {
			$items[] = array(Lang::get('tl_kochstueck'), Lang::get('tl_kochstueck_desc', $ctx->kochstueck_flour_label));
		}
		if (empty($items)) {
			if ($has_st_step) $this->advance_past_parallel();
			return;
		}

		if ($has_st_step) {
			foreach ($items as [$label, $desc]) $this->step_parallel($label, 120, $desc);
			$this->advance_past_parallel();
			return;
		}

		$saved_t = $this->t;
		$this->t = -120 * 60;
		foreach ($items as [$label, $desc]) {
			$this->step_parallel($label, 120, $desc . ' ' . Lang::get('tl_pre_dough_ahead'));
		}
		$this->t = $saved_t;
		$ctx->log('Timeline', 'E: Vorstufen', 'Kein Sauerteig-Schritt → Brueh-/Kochstueck bei -2:00 (2-12h vorher moeglich)');
	}

	private function add_fermentolyse(): void {
		if (!$this->needs_fermentolyse()) return;
		$this->step(Lang::get('tl_fermentolyse'), 15, Lang::get('tl_fermentolyse_desc'));
	}

	private function add_kneading(): void {
		if ($this->ctx->rye_share >= 75) {
			$this->step(Lang::get('tl_knead_rye'), 4, Lang::get('tl_knead_rye_desc'));
		} else {
			$this->step(Lang::get('tl_knead'), 12, Lang::get('tl_knead_desc'));
		}
	}

	private function add_stretch_fold(): int {
		if ($this->ctx->rye_share >= 75) return 0;
		// F.3: 3 Runden im Abstand von 15 min. Die erste Runde kommt nach 15 min Teigruhe,
		// nach der letzten geht es ohne Wartezeit mit der Stockgare weiter.
		$fold_min = 5;
		for ($i = 1; $i <= 3; $i++) {
			$this->t += 15 * 60;
			$desc = $i === 1 ? Lang::get('tl_stretch_fold_desc_first')
				: ($i === 3 ? Lang::get('tl_stretch_fold_desc_last') : Lang::get('tl_stretch_fold_desc'));
			$this->step(Lang::get('tl_stretch_fold', $i), $fold_min, $desc, false);
		}
		$this->t += $fold_min * 60;
		return 45 + $fold_min;
	}

	private function build_warm_only(int $stockgare_total, int $sf_minutes): void {
		$ctx = $this->ctx;
		$rest = max(0, $stockgare_total - $sf_minutes);
		if ($rest > 0) {
			$label = $sf_minutes > 0 ? Lang::get('tl_stockgare_rest') : Lang::get('tl_stockgare');
			$this->step($label, $rest, Lang::get('tl_stockgare_desc'));
		}
		$this->add_forming();
		$stueck_min = $ctx->rye_share >= 75 ? 150 : 90;
		$desc = $ctx->rye_share >= 75
			? Lang::get('tl_stueckgare_rye_desc')
			: Lang::get('tl_stueckgare_desc');
		$this->step(Lang::get('tl_stueckgare'), $stueck_min, $desc);
	}

	/** Kalte Gare: mindestens 6 h, Rest aus dem Zeitbudget. */
	private const COLD_MIN_H = 6;

	private function build_cold_stock(int $time_budget_h): bool {
		$ctx = $this->ctx;
		$formen_min = 10;
		$akklim_min = 30;
		$stueckgare_min = 120;
		$bake_min = $this->baking->get_duration($ctx);
		$budget_min = $time_budget_h * 60;
		$fixed_after = $formen_min + $akklim_min + $stueckgare_min + $bake_min;

		// Anspringzeit zaehlt ab Teigbeginn: Fermentolyse, Kneten und Stretch & Fold sind schon enthalten.
		$since_dough_min = intdiv($this->t - $this->dough_start, 60);
		$elapsed_min = intdiv($this->t, 60);
		$cold_estimate_h = intdiv($budget_min - $elapsed_min - $fixed_after - 120, 60);
		$anspring_min = $this->compute_anspringzeit($time_budget_h, max(self::COLD_MIN_H, $cold_estimate_h));
		$anspring_rest = max(0, $anspring_min - $since_dough_min);
		$available_for_cold = $budget_min - $elapsed_min - $anspring_rest - $fixed_after;
		if (intdiv($available_for_cold, 60) < self::COLD_MIN_H) return false;
		$cold_hours = intdiv($available_for_cold, 60);
		$ctx->log('Timeline', 'F.6: Anspringzeit', $anspring_min . ' min ab Teigbeginn, davon ' . $since_dough_min . ' min Kneten/S&F → Rest ' . $anspring_rest . ' min');
		$ctx->log('Timeline', 'F.6: Kalte Stockgare', floor($available_for_cold / 60) . 'h verfuegbar → ' . $cold_hours . 'h (min ' . self::COLD_MIN_H . 'h)');

		if ($anspring_rest > 0) {
			$this->step(Lang::get('tl_anspring'), $anspring_rest, Lang::get('tl_anspring_desc'));
		}
		$this->step(Lang::get('tl_cold_stock'), $cold_hours * 60, Lang::get('tl_cold_stock_desc', $cold_hours) . $this->cold_hint($cold_hours));
		$this->step(Lang::get('tl_acclimatize'), $akklim_min, Lang::get('tl_acclimatize_desc'));
		$this->add_forming();
		$this->step(Lang::get('tl_stueckgare_warm'), $stueckgare_min, Lang::get('tl_stueckgare_warm_desc'));
		return true;
	}

	private function build_cold_proof(int $stockgare_total, int $sf_minutes, int $time_budget_h): bool {
		$ctx = $this->ctx;
		$rest = max(0, $stockgare_total - $sf_minutes);
		// Restbudget bis zum Backen; vorgeheizt wird waehrend der letzten Minuten im Kuehlschrank.
		$bake_min = $this->baking->get_duration($ctx);
		$available = $time_budget_h * 60 - intdiv($this->t, 60) - $rest - 10 - $bake_min;
		if (intdiv($available, 60) < self::COLD_MIN_H) return false;
		$cold_hours = intdiv($available, 60);
		if ($rest > 0) {
			$this->step(Lang::get('tl_stockgare_rest'), $rest, Lang::get('tl_stockgare_desc'));
		}
		$this->step(Lang::get('tl_form'), 10, Lang::get('tl_form_cold_desc'));
		$ctx->log('Timeline', 'F.6: Kalte Stueckgare', floor($available / 60) . 'h verfuegbar → ' . $cold_hours . 'h (min ' . self::COLD_MIN_H . 'h)');
		$this->step(Lang::get('tl_cold_proof'), $cold_hours * 60, Lang::get('tl_cold_proof_desc', $cold_hours) . $this->cold_hint($cold_hours));
		return true;
	}

	/** Hinweis bei kurzer kalter Gare: Uebernacht mit 8-10 h ist ebenso gut. */
	private function cold_hint(int $cold_hours): string {
		return $cold_hours < 10 ? ' ' . Lang::get('tl_cold_hint') : '';
	}

	private function add_baking(): void {
		$ctx = $this->ctx;
		$preheat = $this->baking->get_preheat($ctx);
		$preheat_start = max(0, $this->t - $preheat * 60);
		$method = $ctx->input['backMethod'];
		$preheat_desc = $method === 'pot'
			? Lang::get('tl_preheat_pot_desc', $preheat)
			: ($method === 'tray' ? Lang::get('tl_preheat_tray_desc', $preheat)
				: Lang::get($method === 'steel' ? 'tl_preheat_steel_desc' : 'tl_preheat_stone_desc', $preheat));

		$this->steps[] = array('time' => $preheat_start, 'label' => Lang::get('tl_preheat'), 'duration' => $preheat, 'desc' => $preheat_desc);
		$bake_min = $this->baking->get_duration($ctx);
		$this->step(Lang::get('tl_bake'), $bake_min, Lang::get('tl_bake_desc'));
		$this->steps[] = array(
			'time' => $this->t, 'label' => Lang::get('tl_cool'), 'duration' => 45,
			'desc' => $ctx->rye_share >= 75
				? Lang::get('tl_cool_rye_desc')
				: Lang::get('tl_cool_desc'),
		);
	}

	private function compute_stockgare_minutes(): int {
		$ctx = $this->ctx;
		$result = 0;

		if ($ctx->rye_share >= 75) {
			if ($ctx->sourdough_pct >= 40) $result = 30;
			elseif ($ctx->sourdough_pct >= 25) $result = 60;
			else $result = 120;
		} else {
			$has_st = $ctx->sourdough_pct > 0;
			$has_hefe = $ctx->yeast_pct > 0 || $ctx->beginner_yeast_pct > 0;

			if ($has_st && !$has_hefe) {
				if ($ctx->sourdough_pct >= 20) $result = 150;
				elseif ($ctx->sourdough_pct >= 15) $result = 210;
				elseif ($ctx->sourdough_pct >= 10) $result = 270;
				else $result = 330;
			} elseif ($has_st && $has_hefe) {
				if ($ctx->sourdough_pct >= 20) $result = 120;
				elseif ($ctx->sourdough_pct >= 15) $result = 180;
				elseif ($ctx->sourdough_pct >= 10) $result = 240;
				elseif ($ctx->sourdough_pct >= 7.5) $result = 300;
				else $result = 360;
			} else {
				if ($ctx->yeast_pct >= 1.0) $result = 105;
				elseif ($ctx->yeast_pct >= 0.3) $result = 180;
				else $result = 300;
			}
		}
		return $result;
	}

	private function compute_anspringzeit(int $time_budget_h, int $cold_hours): int {
		if ($cold_hours >= 16) return 60;
		if ($cold_hours >= 12) return 90;
		return 120;
	}

	private function needs_fermentolyse(): bool {
		$ancient_share = 0;
		$vollkorn_share = 0;
		foreach ($this->ctx->flour_breakdown as $id => $pct) {
			$grain = explode('_', $id, 2)[0];
			if (in_array($grain, array('spelt', 'emmer', 'einkorn', 'kamut'), true)) $ancient_share += $pct;
			if (strpos($id, '_Vollkorn') !== false) $vollkorn_share += $pct;
		}
		return $ancient_share >= 60 || $vollkorn_share >= 60;
	}

	private function step(string $label, int $duration_min, string $desc, bool $advance = true): void {
		$this->steps[] = array('time' => $this->t, 'label' => $label, 'duration' => $duration_min, 'desc' => $desc);
		if ($advance) $this->t += $duration_min * 60;
	}

	private function step_parallel(string $label, int $duration_min, string $desc): void {
		$this->step($label, $duration_min, $desc, false);
	}

	private function advance_past_parallel(): void {
		if (empty($this->steps)) return;
		$max_end = $this->t;
		foreach ($this->steps as $s) {
			$end = $s['time'] + $s['duration'] * 60;
			if ($end > $max_end) $max_end = $end;
		}
		$this->t = $max_end;
	}

	private function add_forming(): void {
		$desc = $this->ctx->rye_share >= 75
			? Lang::get('tl_form_rye_desc')
			: Lang::get('tl_form_desc');
		$this->step(Lang::get('tl_form'), 10, $desc);
	}
}
