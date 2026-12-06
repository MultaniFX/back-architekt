<?php
declare(strict_types=1);

class IngredientsBuilder {

	private RecipeContext $ctx;

	public function build(RecipeContext $ctx): array {
		$this->ctx = $ctx;

		$flour_amounts = array();
		foreach ($ctx->flour_breakdown as $id => $pct) {
			$g = round($ctx->total_flour * $pct / 100, 0);
			if ($g > 0) $flour_amounts[$id] = $g;
		}

		$extras_weight = $this->get_extras_weight($ctx);
		$salt_base = $ctx->total_flour + $extras_weight;
		$salt = round($salt_base * 0.02, 0);
		$ctx->log('Ingredients', Lang::get('ing_salt'), Lang::get('ing_salt') . ': 2% von (' . $ctx->total_flour . 'g ' . Lang::get('ing_flour') . ' + ' . $extras_weight . 'g Extras = ' . $salt_base . 'g) = ' . $salt . 'g');
		$water_main = $ctx->water_total;
		$groups = array();

		// Kochstueck (vor dem Sauerteig, damit es sein Urkorn-Mehl zuerst bekommt)
		if ($ctx->has_kochstueck) {
			$kochstueck_mehl = round($ctx->total_flour * 0.04, 0);
			$kochstueck_water = $kochstueck_mehl * 5;
			$water_main -= $kochstueck_water;
			$taken = $this->subtract_flour_from_grains($flour_amounts, array('spelt', 'emmer', 'einkorn', 'kamut'), $kochstueck_mehl);
			$label = $this->flour_label($taken, Lang::get('ing_flour'));
			$ctx->kochstueck_flour_label = $label;

			$ctx->log('Ingredients', 'E.1: ' . Lang::get('group_kochstueck'), $label . ' ' . $kochstueck_mehl . 'g (4%), ' . Lang::get('ing_water') . ' ' . $kochstueck_water . 'g (1:5), Haupt' . Lang::get('ing_water') . ' -' . $kochstueck_water . 'g');

			$groups['kochstueck'] = array(
				'label' => Lang::get('group_kochstueck'),
				'items' => array(
					array('name' => $label, 'amount' => $kochstueck_mehl, 'unit' => 'g', 'percent' => $this->pct($kochstueck_mehl)),
					array('name' => Lang::get('ing_water'), 'amount' => $kochstueck_water, 'unit' => 'g', 'percent' => $this->pct($kochstueck_water)),
				),
			);
		}

		// Sauerteig
		$plan = $ctx->sourdough_plan();
		if ($plan !== null) {
			$st_types = BrotarchitektData::get_sourdough_types();
			$st = $st_types[$ctx->input['sourdoughType']] ?? $st_types['rye'];
			$st_flour = round($ctx->total_flour * ($ctx->sourdough_pct / 100), 0);

			// C.1: ST-Mehl kommt aus dem passenden Getreide; fehlt es im Rezept, zaehlt es als
			// zusaetzliches Mehl dieser Sorte und wird bei den anderen Mehlen abgezogen.
			$taken = $this->subtract_flour_from_grains($flour_amounts, array($st['flour_grain']), $st_flour);
			$missing = $st_flour - array_sum($taken);
			$label = $this->flour_label($taken, '');
			if ($missing > 0) {
				$this->subtract_flour_from_grains($flour_amounts, null, $missing);
				$default = BrotarchitektData::get_flour_label($st['flour_grain'] . '_' . self::DEFAULT_TYPE[$st['flour_grain']]);
				$label = $label === '' ? $default : $label . ', ' . $default;
			}
			$ctx->sourdough_flour_label = $label;
			$asg = Lang::get('ing_starter', $st['name']);

			if ($plan['type'] === 'ready') {
				$st_water = round($st_flour * (($st['ta'] - 100) / 100), 0);
				$items = array(
					array('name' => Lang::get('ing_sourdough_active', $st['name'], $st_flour, $label, $st_water), 'amount' => $st_flour + $st_water, 'unit' => 'g', 'percent' => $this->pct($st_flour + $st_water)),
				);
			} elseif ($plan['type'] === 'two_stage') {
				// C.3: Stufe 2 = ST1 : Mehl : Wasser 1 : 1 : 1,2 → Stufe 1 traegt ein Drittel des Mehls.
				$f1 = round($st_flour / 3, 0);
				$w1 = $f1;
				$a1 = round($f1 / 10, 0);
				$f2 = $st_flour - $f1;
				$w2 = round($f2 * 1.2, 0);
				$st_water = $w1 + $w2;
				$items = array(
					array('name' => Lang::get('ing_stage', 1) . $asg, 'amount' => $a1, 'unit' => 'g', 'percent' => $this->pct($a1)),
					array('name' => Lang::get('ing_stage', 1) . $label, 'amount' => $f1, 'unit' => 'g', 'percent' => $this->pct($f1)),
					array('name' => Lang::get('ing_stage', 1) . Lang::get('ing_water'), 'amount' => $w1, 'unit' => 'g', 'percent' => $this->pct($w1)),
					array('name' => Lang::get('ing_stage', 2) . $label, 'amount' => $f2, 'unit' => 'g', 'percent' => $this->pct($f2)),
					array('name' => Lang::get('ing_stage', 2) . Lang::get('ing_water'), 'amount' => $w2, 'unit' => 'g', 'percent' => $this->pct($w2)),
				);
			} else {
				[$ra, $rm, $rw] = $plan['ratio'];
				$a = round($st_flour * $ra / $rm, 0);
				$st_water = round($st_flour * $rw / $rm, 0);
				$items = array(
					array('name' => $asg, 'amount' => $a, 'unit' => 'g', 'percent' => $this->pct($a)),
					array('name' => $label, 'amount' => $st_flour, 'unit' => 'g', 'percent' => $this->pct($st_flour)),
					array('name' => Lang::get('ing_water'), 'amount' => $st_water, 'unit' => 'g', 'percent' => $this->pct($st_water)),
				);
			}
			$water_main -= $st_water;
			$ctx->log('Ingredients', 'C.1: ' . Lang::get('group_sourdough'), 'ST-' . Lang::get('ing_flour') . ' ' . $st_flour . 'g ' . $label . ' (' . $ctx->sourdough_pct . '% von ' . $ctx->total_flour . 'g), ST-' . Lang::get('ing_water') . ' ' . $st_water . 'g, Haupt' . Lang::get('ing_water') . ' -' . $st_water . 'g');
			$groups['sourdough'] = array('label' => Lang::get('group_sourdough'), 'items' => $items);
		}

		// Extras / Bruehstueck
		$bruehstueck_items = $this->build_extras($ctx, $water_main);
		$water_main = $bruehstueck_items['water_main'];

		if (!empty($bruehstueck_items['items'])) {
			$groups['bruehstueck'] = array('label' => Lang::get('group_bruehstueck'), 'items' => $bruehstueck_items['items']);
		}

		// Hauptteig
		$water_main = max(0, round($water_main, 0));
		$yeast_total = $ctx->yeast_pct + $ctx->beginner_yeast_pct;
		$hefe_g = round($ctx->total_flour * $yeast_total / 100, 1);

		$ctx->log('Ingredients', Lang::get('group_main'), 'Rest' . Lang::get('ing_water') . ' ' . $water_main . 'g, ' . Lang::get('ing_yeast') . ' ' . $hefe_g . 'g (' . $yeast_total . '%), ' . Lang::get('ing_salt') . ' ' . $salt . 'g (2%)');

		$main_items = array();
		foreach ($flour_amounts as $id => $g) {
			if ($g <= 0) continue;
			$main_items[] = array('name' => BrotarchitektData::get_flour_label($id), 'amount' => $g, 'unit' => 'g', 'percent' => $this->pct($g));
		}
		$water_item = array('name' => Lang::get('ing_water'), 'amount' => $water_main, 'unit' => 'g', 'percent' => $this->pct($water_main));
		// Alles Wasser steckt schon in Sauerteig, Brueh- und Kochstueck: Hinweis statt "0 g".
		if ($water_main <= 0) $water_item['note'] = Lang::get('ing_water_in_pre_doughs');
		$main_items[] = $water_item;
		if ($hefe_g > 0) {
			$main_items[] = array('name' => Lang::get('ing_yeast'), 'amount' => $hefe_g, 'unit' => 'g', 'percent' => $this->pct($hefe_g));
		}
		$main_items[] = array('name' => Lang::get('ing_salt'), 'amount' => $salt, 'unit' => 'g', 'percent' => $this->pct($salt));

		$groups['main'] = array('label' => Lang::get('group_main'), 'items' => $main_items);

		// Feste Reihenfolge: Sauerteig, Kochstueck, Bruehstueck, Hauptteig
		$ordered = array();
		foreach (array('sourdough', 'kochstueck', 'bruehstueck', 'main') as $k) {
			if (isset($groups[$k])) $ordered[$k] = $groups[$k];
		}
		return $ordered;
	}

	public function get_extras_weight(RecipeContext $ctx): float {
		$extras = (array) $ctx->input['extras'];
		$extra_data = BrotarchitektData::get_extras();
		$kern_count = 0;
		$ta_raise_count = 0;
		foreach ($extras as $eid) {
			if (!isset($extra_data[$eid])) continue;
			if ($extra_data[$eid]['category'] === 'kern') $kern_count++;
			else $ta_raise_count++;
		}

		$max_kern = $ctx->level <= 3 ? 20 : 30;
		$weight = 0.0;
		foreach ($extras as $eid) {
			if (!isset($extra_data[$eid])) continue;
			$e = $extra_data[$eid];
			if ($e['category'] === 'kern') $pct = $kern_count === 1 ? 15 : $max_kern / $kern_count;
			else $pct = $ta_raise_count === 1 ? 10 : 5;
			$weight += $ctx->total_flour * $pct / 100;
		}
		$max_weight = $ctx->total_flour * 0.30;
		if ($weight > $max_weight) $weight = $max_weight;
		return $weight;
	}

	private function build_extras(RecipeContext $ctx, float $water_main): array {
		$extras = (array) $ctx->input['extras'];
		$extra_data = BrotarchitektData::get_extras();
		$items = array();
		if (empty($extras)) return array('items' => $items, 'water_main' => $water_main);

		$kern_count = 0;
		$ta_raise_count = 0;
		foreach ($extras as $eid) {
			if (!isset($extra_data[$eid])) continue;
			if ($extra_data[$eid]['category'] === 'kern') $kern_count++;
			else $ta_raise_count++;
		}

		$max_kern = $ctx->level <= 3 ? 20 : 30;
		$h = (int) $ctx->input['timeBudget'];
		$is_quick = $h <= 6;

		$total_pct = 0;
		foreach ($extras as $eid) {
			if (!isset($extra_data[$eid])) continue;
			if ($is_quick && $eid === 'grist') continue;
			$e = $extra_data[$eid];
			if ($e['category'] === 'kern') $total_pct += $kern_count === 1 ? 15 : $max_kern / $kern_count;
			else $total_pct += $ta_raise_count === 1 ? 10 : 5;
		}
		$extras_scale = $total_pct > 30 ? 30 / $total_pct : 1.0;

		$bruehstueck_water_total = 0;

		foreach ($extras as $eid) {
			if (!isset($extra_data[$eid])) continue;
			$e = $extra_data[$eid];
			if ($is_quick && $eid === 'grist') continue;

			if ($e['category'] === 'kern') $pct = $kern_count === 1 ? 15 : $max_kern / $kern_count;
			else $pct = $ta_raise_count === 1 ? 10 : 5;
			$pct *= $extras_scale;
			$amount = round($ctx->total_flour * $pct / 100, 0);

			if ($is_quick) {
				if ($e['category'] === 'kern') {
					$items[] = array('name' => $e['name'] . Lang::get('ing_dry_suffix'), 'amount' => $amount, 'unit' => 'g', 'percent' => $this->pct($amount));
				} else {
					// E.4: gleiche Menge Wasser extra – steht als eigene Zeile, NICHT zusaetzlich im Hauptteig-Wasser.
					$items[] = array('name' => $e['name'] . Lang::get('ing_flour_suffix'), 'amount' => $amount, 'unit' => 'g', 'percent' => $this->pct($amount));
					$bruehstueck_water_total += $amount;
				}
			} elseif ($ctx->bruehstueck_available) {
				$water_extra = round($amount * $e['ratio'], 0);
				$water_main -= $water_extra;
				$items[] = array('name' => $e['name'], 'amount' => $amount, 'unit' => 'g', 'percent' => $this->pct($amount));
				$bruehstueck_water_total += $water_extra;
			} else {
				$items[] = array('name' => $e['name'] . Lang::get('ing_dry_suffix'), 'amount' => $amount, 'unit' => 'g', 'percent' => $this->pct($amount));
			}
		}

		// Wasser einmal zusammengefasst am Ende auflisten
		if ($bruehstueck_water_total > 0) {
			$water_label = $is_quick ? Lang::get('ing_water_extra') : Lang::get('ing_water_hot');
			$items[] = array('name' => $water_label, 'amount' => $bruehstueck_water_total, 'unit' => 'g', 'percent' => $this->pct($bruehstueck_water_total));
		}

		return array('items' => $items, 'water_main' => $water_main);
	}

	private function pct(float $amount): float {
		return $this->ctx->total_flour > 0 ? round($amount / $this->ctx->total_flour * 100, 1) : 0;
	}

	private const DEFAULT_TYPE = array('rye' => '1150', 'wheat' => '1050', 'spelt' => '630');

	/**
	 * Zieht Mehl von den Mehlen der angegebenen Getreide ab (null = von allen).
	 * @return array<string,float> abgezogene Menge je Mehl-ID
	 */
	private function subtract_flour_from_grains(array &$flour_amounts, ?array $grains, float $amount): array {
		$remaining = $amount;
		$taken = array();
		foreach (array_keys($flour_amounts) as $id) {
			if ($remaining <= 0) break;
			if ($grains !== null && !in_array(explode('_', $id, 2)[0], $grains, true)) continue;
			$take = min($remaining, (float) $flour_amounts[$id]);
			if ($take <= 0) continue;
			$flour_amounts[$id] -= $take;
			$remaining -= $take;
			$taken[$id] = $take;
			if ($flour_amounts[$id] <= 0) unset($flour_amounts[$id]);
		}
		return $taken;
	}

	/** Lesbarer Name der verwendeten Mehle, z. B. "Roggen 1150" oder "Dinkel 630 + Emmer 812". */
	private function flour_label(array $taken, string $fallback): string {
		if (empty($taken)) return $fallback;
		return implode(' + ', array_map(fn($id) => BrotarchitektData::get_flour_label($id), array_keys($taken)));
	}
}
