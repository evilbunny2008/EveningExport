<?php
// Step by step advice while a full battery cycle is under way (see cycleFrom() for the plan). It reads the battery,
// the house and the forecasts, and says what to change by hand. Nothing here can reach the inverter.

// A forecast is asked for once an hour at most; an older one is used for up to 6 hours if that fails.
function weekCached(array $cfg): ?array
{
	$db = store(); $db->exec('CREATE TABLE IF NOT EXISTS cache (name TEXT PRIMARY KEY, at INTEGER NOT NULL, data TEXT NOT NULL)');
	$c = $db->query("SELECT at, data FROM cache WHERE name = 'week'")->fetch();
	if ($c && time() - $c['at'] < 3600) return json_decode($c['data'], true);
	try {
		$w = week($cfg);
		$db->prepare("INSERT OR REPLACE INTO cache VALUES ('week', ?, ?)")->execute([time(), json_encode($w)]);
		return $w;
	} catch (Throwable $e) { return $c && time() - $c['at'] < 6 * 3600 ? json_decode($c['data'], true) : null; }
}

// Usual drain on the battery (kW) for each half hour of the day over the last week, when it isn't exporting:
// from 6pm to 9pm what the house takes beyond solar, otherwise what left the battery.
function usualDrain(array $cfg): array
{
	$pv = implode(' + ', array_map(fn($c) => "IFNULL($c, 0)", $cfg['arrays'])); $s = $n = [];
	foreach (fox($cfg)->query("SELECT FLOOR(ts / 1800) * 1800 AS t, AVG(b_dis) / 1000, AVG(GREATEST(load_p - ($pv), 0)) / 1000 FROM fox_minute WHERE n > 0 AND ts >= " . (time() - 7 * 86400) . ' GROUP BY t HAVING COUNT(*) >= 20') as [$t, $dis, $house]) {
		$k = (int)date('G', $t) * 2 + (int)((int)date('i', $t) >= 30);
		$s[$k] = ($s[$k] ?? 0) + ($k >= 36 && $k < 42 ? $house : $dis); $n[$k] = ($n[$k] ?? 0) + 1;
	}
	foreach ($s as $k => $v) $s[$k] = $v / $n[$k];
	return $s;
}

// Usual solar (kW) on the inverter's own panels for each half hour: it shares the inverter's output with the battery.
function usualSolar(array $cfg): array
{
	if (empty($cfg['export_solar'])) return [];
	$s = [];
	foreach (fox($cfg)->query("SELECT HOUR(FROM_UNIXTIME(ts)) * 2 + (MINUTE(FROM_UNIXTIME(ts)) >= 30) AS k, AVG({$cfg['export_solar']}) / 1000 FROM fox_minute WHERE n > 0 AND ts >= " . (time() - 7 * 86400) . ' GROUP BY k') as [$k, $v]) $s[(int)$k] = (float)$v;
	return $s;
}

// What an export from $t at $soc comes to: [when to stop, % then]. It stops once what is left is what the house will use by 11am.
function exportRun(array $cfg, array $usual, array $solar, int $t, float $soc, int $eleven): array
{
	while ($t < $eleven && $soc > $cfg['cycle_low'] + drain($cfg, $usual, $t, $eleven)) {
		$sun = $solar[(int)date('G', $t) * 2 + (int)((int)date('i', $t) >= 30)] ?? 0;
		$soc -= max(0, ($cfg['export_max'] ?? $cfg['export_kw']) - $sun) / $cfg['kwh_per_pct'] / 12; $t += 300;
	}
	return [$t, $soc];
}

// When to start exporting on the day $day, at $soc now: the best paid hours first, so never later than they begin, and
// only as much earlier as it takes to be done by 'export_aim', or the end of the paid hours without one. [start, % then, stop, % then]
function exportPlan(array $cfg, array $usual, array $solar, int $now, float $soc, DateTimeImmutable $day): array
{
	[$first, $best, $end] = array_map(fn($h) => $day->setTime($h, 0)->getTimestamp(), $cfg['export_hours'] ?? [18, 18, 20]);
	if (!empty($cfg['export_aim'])) $end = min($end, $day->setTime(...array_map('intval', explode(':', $cfg['export_aim'])))->getTimestamp());
	$eleven = $day->modify('+1 day')->setTime(11, 0)->getTimestamp(); $plan = null;
	for ($t = max($now, $first); ; $t = min($best, $t + 300)) {
		$v = $soc - drain($cfg, $usual, $now, $t);
		[$stop, $left] = exportRun($cfg, $usual, $solar, $t, $v, $eleven);
		if ($plan && $stop > $end) break;
		$plan = [$t, $v, $stop, $left];
		if ($t >= $best || $stop > $end) break;
	}
	return $plan;
}

// Charging to 100% from the grid: [hours, $]. The house runs from the grid meanwhile, and the last 2% are slow.
function gridCharge(array $cfg, float $soc, ?float $kw = null): array
{
	$kwh = max(0, 100 - $soc) * ($cfg['cycle_charge_kwh'] ?? $cfg['kwh_per_pct']);
	$h = $kwh / ($kw ?? $cfg['cycle_grid_charge'] ?? $cfg['cycle_charge']) + ($kw ? 0 : 0.2);
	return [$h, ($kwh / 0.95 + $cfg['house_kw'] * $h) * $cfg['cycle_price']];
}

// % the house should use between two times.
function drain(array $cfg, array $usual, int $from, int $to): float
{
	$kwh = 0;
	for ($t = $from; $t < $to; $t = $e) {
		$e = min($to, (intdiv($t, 1800) + 1) * 1800);
		$kwh += ($usual[(int)date('G', $t) * 2 + (int)((int)date('i', $t) >= 30)] ?? 1) * ($e - $t) / 3600;
	}
	return $kwh / $cfg['kwh_per_pct'];
}

// The first storm in the forecast between two times, as text; null if there is none, '?' if there is no forecast.
function stormAhead(array $cfg, ?array $w, int $from, int $to): ?string
{
	if (!$w) return '?';
	$known = false;
	for ($t = intdiv($from, 3600) * 3600; $t < $to; $t += 3600) {
		$h = $w['hour'][$t] ?? null;
		if (!$h || $h['code'] === null) continue;
		$known = true;
		if ($h['code'] >= 95 || (($h['cape'] ?? 0) >= 1000 && ($h['rain'] ?? 0) >= 50)) return date('D ga', $t);
	}
	// BoM only says so by the day; today's may already be over, so only count it until 10pm
	for ($d = new DateTimeImmutable("@$from"), $d = $d->setTimezone(new DateTimeZone($cfg['tz']))->setTime(0, 0); $d->getTimestamp() < $to; $d = $d->modify('+1 day')) {
		if ($from < $d->setTime(22, 0)->getTimestamp() && $to > $d->setTime(12, 0)->getTimestamp() && in_array($w['bom'][$d->format('Y-m-d')]['icon'] ?? 0, [16, 19], true)) return $d->format('D') . ' (BoM)';
	}
	return $known ? null : '?';
}

// The advice at $now: [stage, what to do or watch, ...]. $s = the last few minutes: soc, chg, dis, imp, exp (kW), temp.
// $stop: the forecast's stopping level for the export on the evening after the run-down (or the next one), if known.
// $full, $low: when the battery reached 100% and the bottom, or null. $check = cycleFrom() before it starts, else null.
function advice(array $cfg, int $now, DateTimeImmutable $d, ?array $s, ?array $w, array $usual, ?int $full, ?int $low, ?array $check, array $solar = [], ?int $stop = null): array
{
	$at = fn($n, $h, $m = 0) => $d->modify("+$n days")->setTime($h, $m)->getTimestamp();
	$clock = fn($t) => date($t >= $now + 64800 ? 'D g:ia' : 'g:ia', (int)round($t / 300) * 300);
	$min = $cfg['cycle_normal_min']; $max = $cfg['cycle_normal_max']; $bottom = $cfg['cycle_low'];
	if ($now >= $at(4, 0)) return ['over', 'The cycle is over. Check that the on-grid minimum is back to ' . "$min%, the maximum to $max%, and the evening export is on."];
	if (!$s) return ['blind', 'NO READINGS from the inverter in the last 10 minutes, so there is no advice. Check the battery in the app, and stop any forced export until this is back.'];
	$soc = $s['soc']; $out = []; $rate = fn($kw) => $kw / $cfg['kwh_per_pct'];
	if ($s['temp'] >= $cfg['cycle_hot']) $out[] = sprintf('HOT: the battery is at %.0f°. Pause charging and exporting until it cools.', $s['temp']);

	$end = $at(1, ($cfg['export_hours'] ?? [18, 18, 20])[2]);
	$tell = function (array $p) use ($clock, $end, $bottom, $cfg, $usual, $at) {
		$l = sprintf('Export plan: start about %s at about %.0f%%, stop at about %.0f%% around %s (%.1f hours).', date('D g:ia', $p[0]), $p[1], $p[3], $clock($p[2]), ($p[2] - $p[0]) / 3600);
		return $p[2] > $end ? $l . ' Exports after ' . date('ga', $end) . ' earn nothing.' : $l;
	};
	// the inverter's schedules repeat daily and may not go below some level, so they have to be off for the last part
	$floor = $cfg['cycle_schedule_min'] ?? 0; $early = date('ga', $at(1, $cfg['cycle_start']));
	$off = $floor > $bottom ? "DISABLE SCHEDULES for the night and check it is in self use: with them on it won't go below $floor%. The on-grid minimum needs to be $bottom%." : "The on-grid minimum needs to be $bottom%. Make sure the $early charge is off.";
	$evening = $stop ? "the evening export set to stop at $stop% (or off)" : 'the evening export off';
	$again = ($floor > $bottom ? 'Just before 11am, not sooner: turn schedules back on, with' : 'Before 11am: check') . " the 11am to 2pm charge on, the $early charge off, $evening, and the overall maximum at $max%. Once it is charging, set the on-grid minimum to $min%.";
	if ($now < $at(1, 0)) {                                  // the evening before the full charge
		$bad = $check[0] ?? ['no forecast'];
		$out[] = $bad ? 'DON\'T START: ' . implode(', ', $bad) . '. Leave everything on its normal settings.' : 'Forecast: GOOD to go for ' . $d->format('l j F') . '.';
		if ($bad) return ['off', ...$out];
		if ($now < $at(0, 16)) return ['wait', ...$out, 'Charge as normal today. Look again after 4:20pm before deciding.'];
		if ($s['exp'] > 1.5 && $s['dis'] > 1.5) $out[] = 'STILL EXPORTING from the battery: turn off the evening export.';
		elseif ($now < $at(0, 20)) $out[] = 'Turn off the 6pm to 8pm export for tonight.';
		$go = $at(1, $cfg['cycle_start']); $mid = max(0, $soc - drain($cfg, $usual, $now, $go));
		[$h, $cost] = gridCharge($cfg, $mid);
		$out[] = sprintf('Expect about %.0f%% at %s. Then set the maximum to 100%% and charge from the grid: about %.1f hours, roughly $%.2f including the house.', $mid, date('ga', $go), $h, $cost);
		return ['evening', ...$out];
	}

	if (!$full && $now < $at(1, 11)) {                       // charging to 100% after midnight
		if (($x = stormAhead($cfg, $w, $now, $at(3, 16))) && $x !== '?' && $s['chg'] < 1) return ['off', ...$out, "DON'T CHARGE: storms now forecast $x. Go back to normal settings; the cycle can wait."];
		if ($s['chg'] >= 1) $out[] = sprintf('Charging at %.1f kW, now %.0f%%. Should be full about %s.', $s['chg'], $soc, $clock($now + gridCharge($cfg, $soc, $s['chg'])[0] * 3600));
		elseif ($soc >= 97) $out[] = sprintf('At %.0f%% and hardly charging. Leave it until the app shows 100%%.', $soc);
		elseif ($now < $at(1, $cfg['cycle_start'])) $out[] = sprintf('At %.0f%%. Start charging at %s: maximum 100%%, force charge from the grid, about %.1f hours. The battery is still cooling down.', $soc, date('ga', $at(1, $cfg['cycle_start'])), gridCharge($cfg, $soc)[0]);
		else $out[] = sprintf('NOT CHARGING at %.0f%%: set the maximum to 100%% and force charge from the grid. It needs about %.1f hours, best done before 6am while it is cool.', $soc, gridCharge($cfg, $soc)[0]);
		$h = gridCharge($cfg, $soc, $s['chg'] >= 1 ? $s['chg'] : null)[0];
		$out[] = $tell(exportPlan($cfg, $usual, $solar, (int)(max($now, $at(1, $cfg['cycle_start'])) + $h * 3600), 100, $d->modify('+1 day')));
		return ['charge', ...$out];
	}

	$p = $now < $at(1, 18) ? exportPlan($cfg, $usual, $solar, $now, $soc, $d->modify('+1 day')) : null;
	if ($p && $now < $p[0] && !($now >= $at(1, 14) && $s['exp'] > 1.5 && $s['dis'] > 1.5)) {   // full; left alone until the evening
		if (!$full) return ['short', ...$out, sprintf('Never reached 100%%, now %.0f%%. Either let the free power finish it from 11am, or go back to normal settings and try another day.', $soc)];
		$x = stormAhead($cfg, $w, $now, $at(3, 16));
		if ($x && $x !== '?') return ['off', ...$out, "STORMS now forecast $x: don't run the battery down. Keep the on-grid minimum at $min% and go back to normal settings."];
		$out[] = 'Reached 100% at ' . date('g:ia', $full) . '. ' . sprintf('Now %.0f%%.', $soc);
		$free = $now >= $at(1, 11) && $now < $at(1, 14);   // the grid may as well run the house then, and hold the battery
		if ($free && $s['chg'] > 0.5 && $soc <= $max) $out[] = sprintf('Charging at %.1f kW from the free power, which is fine up to %d%%. It should then hold there (Back Up) until 2pm, with the house on the grid.', $s['chg'], $max);
		elseif ($free && $s['dis'] > 0.5) $out[] = sprintf('The battery is giving %.1f kW while the grid is free: turn the 11am to 2pm charge on, up to %d%%, then Back Up.', $s['dis'], $max);
		elseif ($s['chg'] > 0.5) $out[] = sprintf('CHARGING at %.1f kW, which isn\'t wanted now: lower the maximum to below the present level.', $s['chg']);
		elseif ($now < $at(1, 11)) $out[] = ($now < $at(1, 9) ? 'BEFORE 9AM: turn' : 'Turn') . " off the $early charge (schedules repeat every day) and lower the overall maximum to $max% or less, so the sun doesn't refill it. Leave the 11am to 2pm charge on, with Back Up once it reaches its limit, so the free grid runs the house and not the battery.";
		else $out[] = "Resting as planned. Check tonight's export is set and the $early charge is off. Just before the export starts, set the on-grid minimum to $bottom%.";
		$out[] = $tell($p);
		return ['rest', ...$out];
	}

	if ($now < $at(2, 11)) {                                 // running it down
		if ($low) {
			$out[] = 'Reached ' . $bottom . '% at ' . date('g:ia', $low) . '. ' . sprintf('Now %.0f%%.', $soc) . " Leave the on-grid minimum at $bottom% until charging starts at 11am; raising it sooner could draw paid power.";
			$out[] = $again;
			if ($s['imp'] > 0.1) $out[] = sprintf('Using %.1f kW of paid power until the sun or 11am takes over.', $s['imp']);
			return ['bottom', ...$out];
		}
		$x = stormAhead($cfg, $w, $now, $at(3, 0));
		if ($x && $x !== '?') return ['off', ...$out, "STORMS now forecast $x: stop exporting and set the on-grid minimum to " . max($min, $cfg['reserve_storm']) . '% to keep a reserve for a blackout.'];
		if ($x === '?') $out[] = 'No fresh forecast: check for storms yourself.';
		$nine = $at(2, 9);   // on a clear morning the sun has taken over by about then, so estimates are given for both
		// export until what is left is what the house will use by 11am
		$need = fn($t) => $bottom + drain($cfg, $usual, $t, $at(2, 11));
		if ($soc > $need($now) + ($s['exp'] > 1.5 ? 1 : 6) && ($now < $end || ($s['exp'] > 1.5 && $s['dis'] > 1.5))) {   // not worth starting again for a few %, or once it earns nothing
			[$t, $v] = exportRun($cfg, $usual, $solar, $now, $soc, $at(2, 11));
			$out[] = sprintf('%s: at %.0f%%, stop at about %.0f%%, around %s.', $s['exp'] > 1.5 ? 'Keep exporting' : ($now < $at(1, 20) ? 'Export should be running' : 'EXPORT MORE'), $soc, $v, $clock($t));
			if ($now < $nine) {
				[$t9, $v9] = exportRun($cfg, $usual, $solar, $now, $soc, $nine);
				if (round($v9) < round($v)) $out[] = sprintf('If a clear morning lets the sun take over by 9am, it can go on to about %.0f%%, around %s.', $v9, $clock($t9));
			}
			if ($t > $end) $out[] = 'Exports ' . ($now < $end ? 'after ' . date('ga', $end) : 'now') . ' earn nothing, but keep going: running the battery right down is the point of the cycle.';
			if ($now >= $at(1, 19, 30) || $v < $min + 3) $out[] = "The on-grid minimum needs to be $bottom%, or it will stop at $min%.";
		} else {
			$t = $now; $v = $soc; $left = $soc - drain($cfg, $usual, $now, $nine);   // at 9am
			while ($v > $bottom && $t < $at(2, 11)) { $v -= drain($cfg, $usual, $t, $t + 300); $t += 300; }
			$out[] = ($s['exp'] > 1.5 && $s['dis'] > 1.5 ? 'STOP EXPORTING NOW' : 'Let the house run it down') . sprintf(': at %.0f%%, expect %s.', $soc, $v <= $bottom ? "$bottom% about " . $clock($t) : ($now < $nine ? sprintf('about %.0f%% by 9am and ', $left) : 'about ') . sprintf('%.0f%% by 11am', $v));
			if ($v <= $bottom && $t < $at(2, 11)) {   // the grid runs the house from there
				$buy = fn($to) => drain($cfg, $usual, $t, $to) * $cfg['kwh_per_pct'];
				$out[] = $t < $nine ? sprintf('The house then needs about %.1f kWh of paid power by 9am, if a clear morning lets the sun take over, or %.1f kWh by 11am if not.', $buy($nine), $buy($at(2, 11)))
					: sprintf('That is after 9am, so on a clear morning the sun may take over first, at about %.0f%%.', max($bottom, $now < $nine ? $left : $soc));
			}
			$out[] = $now >= $end ? $off : "After the export: $off";
			if ($now >= $at(2, 6)) $out[] = $again;
		}
		if ($s['imp'] > 0.3) $out[] = sprintf('IMPORTING %.1f kW of paid power: check the on-grid minimum isn\'t still at %d%%.', $s['imp'], $min);
		return ['down', ...$out];
	}

	// recharging, over two days
	$n = $now < $at(3, 0) ? 2 : 3;
	if ($n === 3 && $now >= $at(3, 11) && ($soc >= $max - 3 || $now >= $at(3, 20))) return ['done', ...$out, sprintf('Recharged to %.0f%%. Back to normal: on-grid minimum %d%%, maximum %d%%, evening export on at its usual times and stopping level.', $soc, $min, $max)];
	if ($now >= $at($n, 11) && $now < $at($n, 14)) {
		$out[] = $s['chg'] >= 3 || $soc >= $max - 2 ? sprintf('Charging at %.1f kW, now %.0f%%.', $s['chg'], $soc) : sprintf('CHARGING ONLY %.1f kW at %.0f%%: check the 11am to 2pm charge is on, the on-grid minimum is %d%% and the maximum %d%%.', $s['chg'], $soc, $min, $max);
		$out[] = sprintf('Expect about %.0f%% by 2pm.', min($max, $soc + $rate($cfg['cycle_charge']) * ($at($n, 14) - $now) / 3600));
	} else {
		$to = $now < $at($n, 11) ? $at($n, 11) : $at($n + 1, 11);
		$left = $soc - drain($cfg, $usual, $now, $to);
		if ($n === 2 && $now < $at(2, 11)) $out[] = $again;
		$out[] = sprintf('Now %.0f%%. Expect about %.0f%% by 11am %s%s.', $soc, max(0, $left), date('l', $to), $now >= $at($n, 14) && $now < $at($n, 18) ? ', plus any sun it still gets' : '');
		if ($now >= $at($n, 14)) $out[] = $s['exp'] > 1.5 && $s['dis'] > 1.5 ? ($stop && $soc > $stop ? "Exporting, which should stop at $stop%." : 'EXPORTING from the battery: turn off the evening export' . ($stop ? ", as it should have stopped at $stop%." : '.'))
			: ($stop ? "The evening export should be set to stop at $stop% tonight, from the forecast, or be off." : 'Keep the evening export off tonight (schedules repeat every day).');
		if ($left < $min) $out[] = "That is under the usual $min% on-grid minimum" . ($now >= $at($n, 14) ? ', so some paid power is likely in the morning unless the on-grid minimum is lower.' : '.');
	}
	if (($x = stormAhead($cfg, $w, $now, $at(3, 20))) && $x !== '?') $out[] = "Storms forecast $x: keep the battery for a blackout, no export.";
	return ['recharge', ...$out];
}

// What the run from 100% to the bottom measured.
function measured(array $cfg, int $full, int $low): ?string
{
	$q = fox($cfg)->prepare('SELECT SUM(b_dis - b_chg) / 60000, COUNT(*), MAX(soc), MIN(soc) FROM fox_minute WHERE n > 0 AND ts >= ? AND ts <= ?');
	$q->execute([$full, $low]);
	[$kwh, $n, $a, $b] = $q->fetch();
	if ($n < 0.9 * ($low - $full) / 60 || $a - $b < 50) return null;
	return sprintf('Measured: %.1f kWh came out between %.0f%% and %.0f%%, or %.3f kWh per 1%% (%.1f kWh for the whole battery; the plan uses %.2f per 1%%).', $kwh, $a, $b, $kwh / ($a - $b), $kwh / ($a - $b) * 100, $cfg['kwh_per_pct']);
}

// evening.php guide [start YYYY-MM-DD | stop | log]
function guide(array $cfg, array $arg): int
{
	$db = store(); $db->exec('CREATE TABLE IF NOT EXISTS cycle (start TEXT PRIMARY KEY, stopped INTEGER NOT NULL DEFAULT 0, last TEXT)');
	$cmd = $arg[0] ?? '';
	if ($cmd === 'start') {
		$d = DateTimeImmutable::createFromFormat('!Y-m-d', $arg[1] ?? '');
		if (!$d || $d->format('Y-m-d') !== $arg[1]) { fwrite(STDERR, "usage: evening.php guide start YYYY-MM-DD   (the evening without export)\n"); return 2; }
		$db->exec('UPDATE cycle SET stopped = 1');
		$db->prepare('INSERT OR REPLACE INTO cycle (start) VALUES (?)')->execute([$arg[1]]);
	} elseif ($cmd === 'stop') { $db->exec('UPDATE cycle SET stopped = 1'); echo "guide stopped\n"; return 0; }
	elseif (!in_array($cmd, ['', 'log'], true)) { fwrite(STDERR, "usage: evening.php guide [start YYYY-MM-DD | stop | log]\n"); return 2; }
	$c = $db->query('SELECT * FROM cycle WHERE stopped = 0 ORDER BY start DESC LIMIT 1')->fetch();
	if (!$c) { if ($cmd !== 'log') echo "no cycle under way; begin with: evening.php guide start YYYY-MM-DD\n"; return 0; }
	$d = new DateTimeImmutable($c['start']); $now = time(); $w = weekCached($cfg);
	$r = fox($cfg)->query('SELECT AVG(b_chg) / 1000, AVG(b_dis) / 1000, AVG(g_imp) / 1000, AVG(g_exp) / 1000, MAX(bat_t), COUNT(*), MAX(ts) FROM fox_minute WHERE n > 0 AND ts >= ' . ($now - 360))->fetch();
	$soc = fox($cfg)->query('SELECT soc FROM fox_minute WHERE n > 0 AND soc IS NOT NULL AND ts >= ' . ($now - 600) . ' ORDER BY ts DESC LIMIT 1')->fetchColumn();
	$s = $soc === false || !$r[5] ? null : ['soc' => (float)$soc, 'chg' => (float)$r[0], 'dis' => (float)$r[1], 'imp' => (float)$r[2], 'exp' => (float)$r[3], 'temp' => (float)$r[4]];
	$first = function (string $what, int $a, int $b) use ($cfg) { $q = fox($cfg)->prepare("SELECT MIN(ts) FROM fox_minute WHERE n > 0 AND soc $what AND ts >= ? AND ts < ?"); $q->execute([$a, $b]); $t = $q->fetchColumn(); return $t ? (int)$t : null; };
	$at = fn($n, $h) => $d->modify("+$n days")->setTime($h, 0)->getTimestamp();
	$full = $first('>= 100', $at(1, 0), $at(1, 18));
	$low = $full ? $first('<= ' . (float)$cfg['cycle_low'], $at(1, 18), $at(2, 11)) : null;
	$check = null;
	if ($now < $at(1, 0) && $w) {
		[$made, $load] = made($cfg, $w) ?? [null, null];
		$check = $made === null ? [['too few readings to judge the recharge']] : cycleFrom($cfg, $w, $d, $made, $load);
	}
	$stop = null;
	if ($now >= $at(1, 18)) {
		$n = $now < $at(3, 0) ? 2 : 3;
		$x = stormAhead($cfg, $w, max($now, $at($n, 18)), $at($n + 1, 11));
		if ($x === null || $x === '?') $stop = stopLevel($cfg, $d->modify("+$n days"), $x === null ? false : null);   // no export with a storm coming
	}
	$a = advice($cfg, $now, $d, $s, $w, usualDrain($cfg), $full, $low, $check, usualSolar($cfg), $stop);
	if ($low && ($m = measured($cfg, $full, $low))) $a[] = $m;
	// in the log only when something other than the figures changed, or every two hours
	$key = preg_replace('/[\d.:]+(am|pm)?/', '#', implode('|', $a));
	$last = json_decode($c['last'] ?? '', true);
	if ($cmd === 'log' && $last && $last['key'] === $key && $now - $last['at'] < 7200 - 60) return 0;
	if ($cmd === 'log') $db->prepare('UPDATE cycle SET last = ?, stopped = ? WHERE start = ?')->execute([json_encode(['key' => $key, 'at' => $now]), (int)($a[0] === 'over'), $c['start']]);
	echo date('D j M g:ia'), $s ? sprintf('  battery %.0f%%, %.0f°', $s['soc'], $s['temp']) : '', "\n";
	foreach (array_slice($a, 1) as $l) echo "  - $l\n";
	return 0;
}
