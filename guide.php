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
// $full, $low: when the battery reached 100% and the bottom, or null. $check = cycleFrom() before it starts, else null.
function advice(array $cfg, int $now, DateTimeImmutable $d, ?array $s, ?array $w, array $usual, ?int $full, ?int $low, ?array $check): array
{
	$at = fn($n, $h, $m = 0) => $d->modify("+$n days")->setTime($h, $m)->getTimestamp();
	$clock = fn($t) => date($t >= $now + 64800 ? 'D g:ia' : 'g:ia', (int)round($t / 300) * 300);
	$min = $cfg['cycle_normal_min']; $max = $cfg['cycle_normal_max']; $bottom = $cfg['cycle_low'];
	if ($now >= $at(4, 0)) return ['over', 'The cycle is over. Check that the on-grid minimum is back to ' . "$min%, the maximum to $max%, and the evening export is on."];
	if (!$s) return ['blind', 'NO READINGS from the inverter in the last 10 minutes, so there is no advice. Check the battery in the app, and stop any forced export until this is back.'];
	$soc = $s['soc']; $out = []; $rate = fn($kw) => $kw / $cfg['kwh_per_pct'];
	if ($s['temp'] >= $cfg['cycle_hot']) $out[] = sprintf('HOT: the battery is at %.0f°. Pause charging and exporting until it cools.', $s['temp']);

	if ($now < $at(1, 0)) {                                  // the evening before the full charge
		$bad = $check[0] ?? ['no forecast'];
		$out[] = $bad ? 'DON\'T START: ' . implode(', ', $bad) . '. Leave everything on its normal settings.' : 'Forecast: GOOD to go for ' . $d->format('l j F') . '.';
		if ($bad) return ['off', ...$out];
		if ($now < $at(0, 16)) return ['wait', ...$out, 'Charge as normal today. Look again after 4:20pm before deciding.'];
		if ($s['exp'] > 1.5 && $s['dis'] > 1.5) $out[] = 'STILL EXPORTING from the battery: turn off the evening export.';
		elseif ($now < $at(0, 20)) $out[] = 'Turn off the 6pm to 8pm export for tonight.';
		$go = $at(1, $cfg['cycle_start']); $mid = max(0, $soc - drain($cfg, $usual, $now, $go));
		$h = (100 - $mid) / $rate($cfg['cycle_charge']);
		$out[] = sprintf('Expect about %.0f%% at %s. Then set the maximum to 100%% and charge from the grid: about %.1f hours, roughly $%.2f.', $mid, date('ga', $go), $h, (100 - $mid) * $cfg['kwh_per_pct'] / 0.95 * $cfg['cycle_price']);
		return ['evening', ...$out];
	}

	if (!$full && $now < $at(1, 11)) {                       // charging to 100% after midnight
		if (($x = stormAhead($cfg, $w, $now, $at(3, 16))) && $x !== '?' && $s['chg'] < 1) return ['off', ...$out, "DON'T CHARGE: storms now forecast $x. Go back to normal settings; the cycle can wait."];
		if ($s['chg'] >= 1) $out[] = sprintf('Charging at %.1f kW, now %.0f%%. Should be full about %s.', $s['chg'], $soc, $clock($now + (100 - $soc) / $rate($s['chg']) * 3600));
		elseif ($soc >= 97) $out[] = sprintf('At %.0f%% and hardly charging. Leave it until the app shows 100%%.', $soc);
		elseif ($now < $at(1, $cfg['cycle_start'])) $out[] = sprintf('At %.0f%%. Start charging at %s: maximum 100%%, force charge from the grid, about %.1f hours. The battery is still cooling down.', $soc, date('ga', $at(1, $cfg['cycle_start'])), (100 - $soc) / $rate($cfg['cycle_charge']));
		else $out[] = sprintf('NOT CHARGING at %.0f%%: set the maximum to 100%% and force charge from the grid. It needs about %.1f hours, best done before 6am while it is cool.', $soc, (100 - $soc) / $rate($cfg['cycle_charge']));
		return ['charge', ...$out];
	}

	if ($now < $at(1, 18)) {                                 // full; left alone until the evening
		if (!$full) return ['short', ...$out, sprintf('Never reached 100%%, now %.0f%%. Either let the free power finish it from 11am, or go back to normal settings and try another day.', $soc)];
		$x = stormAhead($cfg, $w, $now, $at(3, 16));
		if ($x && $x !== '?') return ['off', ...$out, "STORMS now forecast $x: don't run the battery down. Keep the on-grid minimum at $min% and go back to normal settings."];
		$out[] = 'Reached 100% at ' . date('g:ia', $full) . '. ' . sprintf('Now %.0f%%.', $soc);
		if ($s['chg'] > 0.5) $out[] = sprintf('CHARGING at %.1f kW, which isn\'t wanted today: %s', $s['chg'], $now >= $at(1, 11) && $now < $at(1, 14) && $s['imp'] > 1 ? 'turn off the 11am to 2pm charge.' : 'lower the maximum to below the present level.');
		elseif ($now < $at(1, 11)) $out[] = 'Turn off the 11am to 2pm charge and lower the maximum to about 80%, so the sun doesn\'t refill it.';
		else $out[] = 'Resting as planned. Turn the 6pm to 8pm export back on for tonight.';
		return ['rest', ...$out];
	}

	if ($now < $at(2, 11)) {                                 // running it down
		if ($low) {
			$out[] = 'Reached ' . $bottom . '% at ' . date('g:ia', $low) . '. ' . sprintf('Now %.0f%%.', $soc) . " Leave the on-grid minimum at $bottom% until charging starts at 11am; raising it sooner could draw paid power.";
			if ($s['imp'] > 0.1) $out[] = sprintf('Using %.1f kW of paid power until the sun or 11am takes over.', $s['imp']);
			return ['bottom', ...$out];
		}
		$x = stormAhead($cfg, $w, $now, $at(3, 0));
		if ($x && $x !== '?') return ['off', ...$out, "STORMS now forecast $x: stop exporting and set the on-grid minimum to " . max($min, $cfg['reserve_storm']) . '% to keep a reserve for a blackout.'];
		if ($x === '?') $out[] = 'No fresh forecast: check for storms yourself.';
		// export until what is left is what the house will use by 11am
		$need = fn($t) => $bottom + drain($cfg, $usual, $t, $at(2, 11));
		if ($soc > $need($now) + ($s['exp'] > 1.5 ? 1 : 6) && $now < $at(2, 9)) {   // not worth starting again for a few %
			$t = $now; $v = $soc;
			while ($v > $need($t) && $t < $at(2, 11)) { $t += 300; $v -= $rate($cfg['export_kw']) / 12; }
			$out[] = sprintf('%s: at %.0f%%, stop at about %.0f%%, around %s.', $s['exp'] > 1.5 ? 'Keep exporting' : ($now < $at(1, 20) ? 'Export should be running' : 'EXPORT MORE'), $soc, $v, $clock($t));
			if ($now >= $at(1, 19, 30) || $v < $min + 3) $out[] = "The on-grid minimum needs to be $bottom%, or it will stop at $min%.";
		} else {
			$t = $now; $v = $soc;
			while ($v > $bottom && $t < $at(2, 11)) { $v -= drain($cfg, $usual, $t, $t + 300); $t += 300; }
			$out[] = ($s['exp'] > 1.5 && $s['dis'] > 1.5 ? 'STOP EXPORTING NOW' : 'Let the house run it down') . sprintf(': at %.0f%%, expect %s.', $soc, $v <= $bottom ? "$bottom% about " . $clock($t) : sprintf('about %.0f%% by 11am', $v));
			$out[] = "The on-grid minimum needs to be $bottom%.";
		}
		if ($s['imp'] > 0.3) $out[] = sprintf('IMPORTING %.1f kW of paid power: check the on-grid minimum isn\'t still at %d%%.', $s['imp'], $min);
		return ['down', ...$out];
	}

	// recharging, over two days
	$n = $now < $at(3, 0) ? 2 : 3;
	if ($n === 3 && $now >= $at(3, 11) && ($soc >= $max - 3 || $now >= $at(3, 20))) return ['done', ...$out, sprintf('Recharged to %.0f%%. Back to normal: on-grid minimum %d%%, maximum %d%%, evening export on.', $soc, $min, $max)];
	if ($now >= $at($n, 11) && $now < $at($n, 14)) {
		$out[] = $s['chg'] >= 3 || $soc >= $max - 2 ? sprintf('Charging at %.1f kW, now %.0f%%.', $s['chg'], $soc) : sprintf('CHARGING ONLY %.1f kW at %.0f%%: check the 11am to 2pm charge is on, the on-grid minimum is %d%% and the maximum %d%%.', $s['chg'], $soc, $min, $max);
		$out[] = sprintf('Expect about %.0f%% by 2pm.', min($max, $soc + $rate($cfg['cycle_charge']) * ($at($n, 14) - $now) / 3600));
	} else {
		$to = $now < $at($n, 11) ? $at($n, 11) : $at($n + 1, 11);
		$left = $soc - drain($cfg, $usual, $now, $to);
		$out[] = sprintf('Now %.0f%%. Expect about %.0f%% by 11am %s%s.', $soc, max(0, $left), date('l', $to), $now >= $at($n, 14) && $now < $at($n, 18) ? ', plus any sun it still gets' : '');
		if ($now >= $at($n, 14)) $out[] = $s['exp'] > 1.5 && $s['dis'] > 1.5 ? 'EXPORTING from the battery: turn off the evening export.' : 'Keep the evening export off tonight.';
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
	$a = advice($cfg, $now, $d, $s, $w, usualDrain($cfg), $full, $low, $check);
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
