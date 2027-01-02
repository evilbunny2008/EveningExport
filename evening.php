#!/usr/bin/env php
<?php
// Evening forecast recorder. Reads forecasts and the weather station; controls nothing.
//   evening.php collect    fetch the hourly forecasts and store them (run every 3 hours)
//   evening.php solar      fetch the Solcast forecast for every array (uses one request per array)
//   evening.php morning    when solar should take over from the battery tomorrow
//   evening.php plan       work out tonight's stopping level and record it (cron, 5:55pm to 7:30pm)
//   evening.php review     record how last night went (cron, after 11am), then list the plans
//   evening.php cycle      suggest a date for a full battery cycle, 100% down to 5% (cron, daily); changes nothing
//   evening.php guide      advice at each step of a full cycle (guide start YYYY-MM-DD, guide stop); changes nothing
//   evening.php accuracy   how wrong each source has been on past evenings
//   evening.php tonight    when the aircon should be off: cool enough to open the windows, or bedtime
if (PHP_SAPI !== 'cli') exit;
$cfg = require __DIR__ . '/config.php';
date_default_timezone_set($cfg['tz']);
// Lowest % each version of the battery is rated to go to. Anything but 'au' gets the careful limit.
$floor = strtolower($cfg['battery'] ?? '') === 'au' ? 0 : 10;
foreach (['reserve', 'reserve_storm', 'cycle_low', 'cycle_normal_min'] as $k) $cfg[$k] = max($floor, $cfg[$k]);
const SOURCES = ['bom', 'openmeteo'];
require __DIR__ . '/guide.php';

function store(): PDO
{
	static $db;
	if (!$db) {
		$db = new PDO('sqlite:' . (getenv('EVENING_DB') ?: __DIR__ . '/data/forecast.sqlite'));
		$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
		// every fetch is kept, so a forecast can be judged as it stood at the time
		$db->exec('CREATE TABLE IF NOT EXISTS forecast (source TEXT NOT NULL, fetched INTEGER NOT NULL, ts INTEGER NOT NULL,
			temp REAL, apparent REAL, humidity REAL, PRIMARY KEY (source, ts, fetched)) WITHOUT ROWID');
		// Solcast, kW per array, ts = start of the half hour; p10 = a poor (1 in 10) outcome, p90 = a good one
		$db->exec('CREATE TABLE IF NOT EXISTS solar (site INTEGER NOT NULL, fetched INTEGER NOT NULL, ts INTEGER NOT NULL,
			kw REAL, p10 REAL, p90 REAL, PRIMARY KEY (site, ts, fetched)) WITHOUT ROWID');
		// Solcast's own estimate of past output, saved by hand from its website; used where no forecast was kept
		$db->exec('CREATE TABLE IF NOT EXISTS solar_past (site INTEGER NOT NULL, ts INTEGER NOT NULL, kw REAL, PRIMARY KEY (site, ts)) WITHOUT ROWID');
		// one row per night: battery % at 8pm, the lowest before 11am, and the weather. clean = 0: exported, charged or imported overnight
		// (meter compensation alone sends out up to about 1.5 kWh a night, which is normal use here)
		$db->exec('CREATE TABLE IF NOT EXISTS night (day TEXT PRIMARY KEY, soc8 REAL, low REAL, hot REAL, cold REAL, clean INTEGER NOT NULL, away INTEGER NOT NULL DEFAULT 0) WITHOUT ROWID');
		// away = 1: nobody seemed to be home, so the night says nothing about what the house needs
		if (!in_array('away', array_column($db->query('PRAGMA table_info(night)')->fetchAll(), 'name'), true)) $db->exec('ALTER TABLE night ADD COLUMN away INTEGER NOT NULL DEFAULT 0');
		// every plan made; level = needed at 8pm, stop = when to end the export given the time it would get there
		$db->exec('CREATE TABLE IF NOT EXISTS plan (day TEXT NOT NULL, made INTEGER NOT NULL, soc REAL, use_pct REAL, spare REAL, solar REAL,
			reserve REAL, storm INTEGER, level REAL, stop REAL, PRIMARY KEY (day, made)) WITHOUT ROWID');
	}
	return $db;
}

function getJson(string $url, string $header = ''): array
{
	$ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 30, 'header' => $header]]);
	$body = @file_get_contents($url, false, $ctx);
	$status = $http_response_header[0] ?? 'no response';
	if ($body === false || !preg_match('#^HTTP/\S+ 200#', $status)) throw new RuntimeException($status);
	$d = json_decode($body, true);
	if (!is_array($d)) throw new RuntimeException('invalid JSON');
	return $d;
}

// Each returns [epoch, temp, apparent, humidity] per hour.
function fetchBom(array $cfg): array
{
	$d = getJson("https://api.bom.gov.au/apikey/v1/forecasts/1hourly/{$cfg['bom_grid']}?timezone=" . rawurlencode($cfg['tz']));
	$out = [];
	foreach ($d['fcst'] ?? [] as $day) foreach ($day['1hourly'] ?? [] as $h) {
		$a = $h['atm']['surf_air'] ?? [];
		if (isset($a['temp_cel'])) $out[] = [strtotime($h['time_utc']), $a['temp_cel'], $a['temp_apparent_cel'] ?? null, $a['hum_relative_percent'] ?? null];
	}
	return $out;
}

function fetchOpenmeteo(array $cfg): array
{
	$h = getJson("https://api.open-meteo.com/v1/forecast?latitude={$cfg['lat']}&longitude={$cfg['lon']}"
		. '&hourly=temperature_2m,apparent_temperature,relative_humidity_2m&timeformat=unixtime&forecast_days=7')['hourly'] ?? [];
	$out = [];
	foreach ($h['time'] ?? [] as $i => $t) {
		if ($h['temperature_2m'][$i] !== null) $out[] = [$t, $h['temperature_2m'][$i], $h['apparent_temperature'][$i], $h['relative_humidity_2m'][$i]];
	}
	return $out;
}

function collect(array $cfg): int
{
	$now = time(); $bad = 0;
	foreach (SOURCES as $s) {
		if ($s === 'bom' && !$cfg['bom_grid']) continue;
		try {
			$rows = $s === 'bom' ? fetchBom($cfg) : fetchOpenmeteo($cfg);
			if (!$rows) throw new RuntimeException('no hours in the reply');
			$db = store(); $db->beginTransaction();
			$q = $db->prepare('INSERT OR REPLACE INTO forecast VALUES (?, ?, ?, ?, ?, ?)');
			$n = 0;
			foreach ($rows as [$t, $temp, $app, $hum]) if ($t >= $now - 3600) { $q->execute([$s, $now, $t, $temp, $app, $hum]); $n++; }
			$db->commit();
			echo date('c'), " $s: $n hours\n";
		} catch (Throwable $e) { fwrite(STDERR, date('c') . " $s: " . $e->getMessage() . "\n"); $bad++; }
	}
	return $bad ? 1 : 0;
}

// All arrays or nothing: a total with one array missing would be wrong.
function solar(array $cfg): int
{
	$c = parse_ini_file($cfg['solcast_conf'], true, INI_SCANNER_RAW)['Solcast'] ?? [];
	$now = time(); $rows = [];
	try {
		foreach ([1, 2] as $i) {
			$id = trim($c["siteid$i"] ?? '');
			if ($id === '') continue;
			$d = getJson('https://api.solcast.com.au/rooftop_sites/' . rawurlencode($id) . '/forecasts?format=json&hours=48', 'Authorization: Bearer ' . trim($c['apikey'] ?? ''));
			foreach ($d['forecasts'] ?? [] as $f) $rows[] = [$i, $now, strtotime($f['period_end']) - 1800, $f['pv_estimate'], $f['pv_estimate10'], $f['pv_estimate90']];
		}
		if (!$rows) throw new RuntimeException('no forecast in the reply');
	} catch (Throwable $e) { fwrite(STDERR, date('c') . ' solcast: ' . $e->getMessage() . "\n"); return 1; }
	$db = store(); $db->beginTransaction();
	$q = $db->prepare('INSERT INTO solar VALUES (?, ?, ?, ?, ?, ?)');
	foreach ($rows as $r) $q->execute($r);
	$db->commit();
	echo date('c'), ' solcast: ', count($rows), " half hours\n";
	return 0;
}

// What each array really made as a share of what Solcast said, per half hour of the day, over the last
// 'solar_days' days. Shading Solcast can't know about shows up here. Keyed by UTC half hour, so a
// clock change doesn't shift it. [site => [slot => ratio]], and the number of days used.
function shading(array $cfg): array
{
	$fox = fox($cfg); $since = time() - $cfg['solar_days'] * 86400; $out = []; $days = [];
	foreach ($cfg['arrays'] as $site => $col) {
		$q = $fox->prepare("SELECT FLOOR(ts / 1800) * 1800 AS t, AVG($col) / 1000 FROM fox_minute WHERE ts >= ? AND n > 0 AND $col IS NOT NULL GROUP BY t HAVING COUNT(*) >= 20");
		$q->execute([$since]);
		$real = $q->fetchAll(PDO::FETCH_KEY_PAIR);
		$q = store()->prepare('SELECT ts, kw FROM solar_past WHERE site = ? AND ts >= ?');
		$q->execute([$site, $since]);
		$said = $q->fetchAll(PDO::FETCH_KEY_PAIR);
		// the last forecast made before each half hour
		$q = store()->prepare('SELECT ts, kw FROM solar s WHERE site = ? AND ts >= ? AND fetched = (SELECT MAX(fetched) FROM solar WHERE site = s.site AND ts = s.ts AND fetched <= s.ts)');
		$q->execute([$site, $since]);
		$said = $q->fetchAll(PDO::FETCH_KEY_PAIR) + $said;
		$a = $b = [];
		foreach ($said as $t => $kw) if (isset($real[$t])) {
			$k = intdiv($t % 86400, 1800);
			$a[$k] = ($a[$k] ?? 0) + $real[$t]; $b[$k] = ($b[$k] ?? 0) + $kw;
			$d = date('Y-m-d', $t); $days[$d] = ($days[$d] ?? 0) + 1;
		}
		foreach ($b as $k => $v) if ($v >= 0.1) $out[$site][$k] = min(1.2, $a[$k] / $v);
	}
	return [$out, count(array_filter($days, fn($c) => $c >= 30))];   // not days with only a few readings
}

// When all arrays together first cover the house load and stay above it for an hour.
function morning(array $cfg): void
{
	$d = new DateTimeImmutable((int)date('G') < 11 ? 'today' : 'tomorrow');
	$q = store()->prepare('SELECT ts, site, kw, p10 FROM solar WHERE fetched = (SELECT MAX(fetched) FROM solar) AND ts >= ? AND ts < ? ORDER BY ts');
	$q->execute([$d->setTime(4, 0)->getTimestamp(), $d->setTime(21, 0)->getTimestamp()]);
	[$ratio, $n] = shading($cfg);
	$r = [];
	foreach ($q->fetchAll(PDO::FETCH_NUM) as [$t, $site, $kw, $p10]) {
		$k = $ratio[$site][intdiv($t % 86400, 1800)] ?? 1;
		$r[$t] ??= [$t, 0, 0];
		$r[$t][1] += $kw * $k; $r[$t][2] += $p10 * $k;
	}
	$r = array_values($r);
	if (!$r) { echo "no Solcast forecast for that day\n"; return; }
	foreach ([1 => 'likely', 2 => 'poor (1 in 10)'] as $k => $l) {
		$t = null;
		foreach ($r as $i => $x) if ($x[$k] >= $cfg['house_kw'] && ($r[$i + 1][$k] ?? 0) >= $cfg['house_kw']) { $t = $x[0]; break; }
		printf("%s %-15s solar covers the house from %s; %.1f kWh over the day\n", $d->format('D j M'), $l, $t ? date('g:ia', $t) : 'never', array_sum(array_column($r, $k)) / 2);
	}
	echo $n ? "corrected for shading from $n days\n" : "not corrected: no past days to compare yet\n";
}

// Station temperature at each hour in [$a, $b]: the mean of the readings within 10 minutes of it.
function station(array $cfg, int $a, int $b): array
{
	if (!$cfg['weewx']['user']) return [];
	static $db;
	$w = $cfg['weewx'];
	$db ??= new PDO("mysql:host={$w['host']};dbname={$w['name']}", $w['user'], $w['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$q = $db->prepare('SELECT ROUND(dateTime / 3600) * 3600 AS h, AVG(outTemp) FROM archive
		WHERE dateTime BETWEEN ? AND ? AND outTemp IS NOT NULL AND ABS(dateTime - ROUND(dateTime / 3600) * 3600) <= 600 GROUP BY h');
	$q->execute([$a - 600, $b + 600]);
	return array_map('floatval', $q->fetchAll(PDO::FETCH_KEY_PAIR));
}

// The forecast for $day's evening (6pm to midnight) as it stood at $by.
function asOf(string $source, int $from, int $to, int $by): array
{
	$q = store()->prepare('SELECT ts, temp FROM forecast WHERE source = ? AND ts BETWEEN ? AND ?
		AND fetched = (SELECT MAX(fetched) FROM forecast WHERE source = ? AND fetched <= ? AND fetched > ?) ORDER BY ts');
	$q->execute([$source, $from, $to, $source, $by, $by - 86400]);
	return array_map('floatval', $q->fetchAll(PDO::FETCH_KEY_PAIR));
}

// Errors of the forecast as it stood at 5pm, one mean per evening (station minus forecast), so a
// bad evening counts once and not six times. 'bias' is the usual error; 'buffer' covers 9 in 10 evenings.
function errors(array $cfg, string $source, ?array $truth = null): array
{
	$e = [];
	for ($i = 1; $i <= $cfg['track_days']; $i++) {
		$d = new DateTimeImmutable("today -$i days");
		$a = $d->setTime(18, 0)->getTimestamp(); $b = $d->setTime(23, 0)->getTimestamp();
		$f = asOf($source, $a, $b, $d->setTime(17, 0)->getTimestamp());
		if (!$f) continue;
		$s = $truth ?? station($cfg, $a, $b);
		$x = [];
		foreach ($f as $t => $v) if (isset($s[$t])) $x[] = $s[$t] - $v;
		if (count($x) >= 4) $e[$d->format('Y-m-d')] = array_sum($x) / count($x);
	}
	$n = count($e);
	if ($n < $cfg['min_evenings']) return ['n' => $n, 'measured' => false, 'bias' => $cfg['bias'], 'buffer' => $cfg['buffer'], 'days' => $e];
	$v = array_values($e); sort($v);
	$bias = array_sum($v) / $n;
	return ['n' => $n, 'measured' => true, 'bias' => $bias, 'buffer' => max(0.5, $v[(int)ceil(0.9 * $n) - 1] - $bias), 'days' => $e];
}

// When the temperature last drops to $limit between 6pm and 6am: an epoch, or null if it is already
// below at 6pm. The end of the night is returned if it never gets there.
function crossing(array $temps, float $limit): ?int
{
	$last = null; $ts = array_keys($temps);
	foreach ($ts as $i => $t) {
		if ($temps[$t] <= $limit) continue;
		if (!isset($ts[$i + 1])) return $t;
		$n = $temps[$ts[$i + 1]];
		$last = $n <= $limit ? (int)($t + ($temps[$t] - $limit) / ($temps[$t] - $n) * ($ts[$i + 1] - $t)) : $ts[$i + 1];
	}
	return $last;
}

// When the aircon should be off: once it is cool enough outside, or at bedtime if that comes first.
function acOff(array $temps, float $limit, int $bed): ?int
{
	$c = crossing($temps, $limit);
	return $c === null ? null : min($c, $bed);
}

function tonight(array $cfg): void
{
	$now = time(); $d = new DateTimeImmutable((int)date('G') < 6 ? 'yesterday' : 'today');
	$a = $d->setTime(18, 0)->getTimestamp(); $b = $d->modify('+1 day')->setTime(6, 0)->getTimestamp();
	[$h, $m] = array_map('intval', explode(':', $cfg['bed'] ?? '24:00'));
	$bed = $d->modify($h < 12 ? '+1 day' : '+0 day')->setTime($h, $m)->getTimestamp();   // 24:00 is midnight at the end of $d
	$say = fn($t) => $t === null ? 'before 6pm' : date('g:ia', $t) . ($t === $bed ? ' (bedtime)' : '');
	foreach (SOURCES as $s) {
		$f = asOf($s, $a, $b, $now);
		if (!$f) { echo "$s: no forecast in the last day\n"; continue; }
		$e = errors($cfg, $s);
		$shift = fn($by) => array_map(fn($t) => $t + $by, $f);
		printf("%-10s aircon off (%.0f° or bedtime): forecast %s, corrected %s, plan for %s   (correction %+.1f°, buffer %.1f°, %s)\n", $s, $cfg['ac_off'],
			$say(acOff($f, $cfg['ac_off'], $bed)), $say(acOff($shift($e['bias']), $cfg['ac_off'], $bed)),
			$say(acOff($shift($e['bias'] + $e['buffer']), $cfg['ac_off'], $bed)), $e['bias'], $e['buffer'],
			$e['measured'] ? "from {$e['n']} evenings" : "starting guess, {$e['n']} evenings so far");
	}
}

function fox(array $cfg): PDO
{
	static $db;
	$f = (require $cfg['fox_config'])['db'];
	return $db ??= new PDO("mysql:host={$f['host']};dbname={$f['name']}", $f['user'], $f['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM]);
}

// How warm the evening and how cold the night: degree-hours over 24° from 8pm to midnight, and the
// mean degrees under 15° from 10pm to 8am. Null if any hour is missing.
function weather(DateTimeImmutable $d, array $temps): ?array
{
	$a = $d->setTime(20, 0)->getTimestamp(); $hot = $cold = 0;
	for ($i = 0; $i < 12; $i++) {
		$t = $temps[$a + $i * 3600] ?? null;
		if ($t === null) return null;
		if ($i < 4) $hot += max(0, $t - 24);
		if ($i >= 2) $cold += max(0, 15 - $t) / 10;
	}
	return [$hot, $cold];
}

// Least squares: the weights for each column of $x that best give $y.
function fit(array $x, array $y): array
{
	$k = count($x[0]); $a = [];
	for ($i = 0; $i < $k; $i++) {
		for ($j = 0; $j < $k; $j++) { $a[$i][$j] = $i === $j ? 0.001 : 0; foreach ($x as $r) $a[$i][$j] += $r[$i] * $r[$j]; }
		$a[$i][$k] = 0; foreach ($x as $n => $r) $a[$i][$k] += $r[$i] * $y[$n];
	}
	for ($i = 0; $i < $k; $i++) for ($q = 0; $q < $k; $q++) if ($q !== $i) {
		$f = $a[$q][$i] / $a[$i][$i];
		for ($j = $i; $j <= $k; $j++) $a[$q][$j] -= $f * $a[$i][$j];
	}
	return array_map(fn($i) => $a[$i][$k] / $a[$i][$i], range(0, $k - 1));
}

// Nobody home? From the house load (kW) at 5pm to midnight and 6am to 11am: a home in use has a kettle, an oven or
// an aircon on now and then, an empty one hardly passes 1 kW. Very quiet days at home can match too, which does no harm.
function nobodyHome(array $kw): bool
{
	return $kw && max($kw) <= 1.5 && count(array_filter($kw, fn($v) => $v > 1)) <= 0.01 * count($kw);
}

// Expected overnight drop in % for the given weather, and the margin that would have covered
// 'cover' of past nights, each judged only from the nights before it.
function predict(array $cfg, float $hot, float $cold): array
{
	$x = $y = $err = [];
	$recent = function () use (&$y) { $v = array_slice($y, -7); sort($v); return $v[intdiv(count($v), 2)] ?? 25; };
	$dot = fn($w, $r) => array_sum(array_map(fn($a, $b) => $a * $b, $w, $r));
	foreach (store()->query('SELECT soc8 - low AS used, hot, cold FROM night WHERE clean = 1 AND away = 0 ORDER BY day') as $n) {
		$row = [1, $n['hot'], $n['cold'], $recent()];
		if (count($y) >= 40) $err[] = $n['used'] - $dot(fit($x, $y), $row);
		$x[] = $row; $y[] = $n['used'];
	}
	if (count($err) < 40) throw new RuntimeException('not enough past nights');
	sort($err);
	return [max(0, $dot(fit($x, $y), [1, $hot, $cold, $recent()])), max(0, $err[(int)ceil($cfg['cover'] * count($err)) - 1])];
}

// Thunderstorms forecast between now and 11am? Null if it can't be checked.
function storm(array $cfg, int $to): ?bool
{
	try {
		$h = getJson("https://api.open-meteo.com/v1/forecast?latitude={$cfg['lat']}&longitude={$cfg['lon']}&hourly=weather_code,cape,precipitation_probability&timeformat=unixtime&forecast_days=2")['hourly'];
		foreach ($h['time'] as $i => $t) if ($t >= time() - 3600 && $t <= $to) {
			// the thunderstorm code is often missing on stormy evenings, so also go by storm energy with likely rain
			if (($h['weather_code'][$i] ?? 0) >= 95 || (($h['cape'][$i] ?? 0) >= 1000 && ($h['precipitation_probability'][$i] ?? 0) >= 50)) return true;
		}
		return false;
	} catch (Throwable $e) { return null; }
}

// Battery % the house needs between 6am and 11am beyond what solar gives, for a [ts => kW] forecast.
function morningNeed(array $cfg, array $kw): float
{
	$n = 0; foreach ($kw as $v) $n += max(0, $cfg['house_kw'] - $v) / 2;
	return $n / $cfg['kwh_per_pct'];
}

// Extra % needed tomorrow because it will be cloudier than the last week. Null without a fresh forecast.
function cloudy(array $cfg, DateTimeImmutable $d): ?float
{
	$a = $d->modify('+1 day')->setTime(6, 0)->getTimestamp();
	[$ratio] = shading($cfg);
	$q = store()->prepare('SELECT ts, site, kw FROM solar WHERE fetched = (SELECT MAX(fetched) FROM solar WHERE fetched > ?) AND ts >= ? AND ts < ?');
	$q->execute([time() - 28800, $a, $a + 5 * 3600]);
	$kw = [];
	foreach ($q->fetchAll(PDO::FETCH_NUM) as [$t, $site, $v]) $kw[$t] = ($kw[$t] ?? 0) + $v * ($ratio[$site][intdiv($t % 86400, 1800)] ?? 1);
	if (count($kw) < 10) return null;
	$past = [];
	$q = fox($cfg)->prepare('SELECT FLOOR(ts / 1800) * 1800 AS t, AVG(' . implode(' + ', array_map(fn($c) => "IFNULL($c, 0)", $cfg['arrays'])) . ') / 1000 FROM fox_minute WHERE n > 0 AND ts >= ? AND ts < ? GROUP BY t');
	for ($i = 0; $i < 7; $i++) {
		$b = $d->modify("-$i days")->setTime(6, 0)->getTimestamp();
		$q->execute([$b, $b + 5 * 3600]);
		$v = $q->fetchAll(PDO::FETCH_KEY_PAIR);
		if (count($v) === 10) $past[] = morningNeed($cfg, $v);
	}
	return $past ? max(0, morningNeed($cfg, $kw) - array_sum($past) / count($past)) : null;
}

// What the battery needs at 8pm on the day $d, as forecast now: [overnight, margin, cloudy morning (null: no fresh
// forecast), reserve, all of it], in %. Null without a weather forecast. $storm: null if it can't be checked.
function needs(array $cfg, DateTimeImmutable $d, ?bool $storm): ?array
{
	$now = time(); $from = max($now - 3600, $d->setTime(17, 0)->getTimestamp()); $to = $d->modify('+1 day')->setTime(11, 0)->getTimestamp();
	// the warmer source for the evening (corrected), the colder one for the night (as forecast)
	$hot = $cold = null;
	foreach (SOURCES as $s) {
		$f = asOf($s, $from, $to, $now);
		$bias = max(0, errors($cfg, $s)['bias']);
		if (!$f || !($w = weather($d, $f))) continue;
		$hot = max($hot ?? 0, weather($d, array_map(fn($t) => $t + $bias, $f))[0]); $cold = max($cold ?? 0, $w[1]);
	}
	if ($hot === null) return null;
	[$use, $spare] = predict($cfg, $hot, $cold);
	$solar = cloudy($cfg, $d);
	$reserve = $storm === false ? $cfg['reserve'] : $cfg['reserve_storm'];   // can't tell: assume a storm
	return [$use, $spare, $solar, $reserve, $reserve + $use + $spare + ($solar ?? $cfg['solar_unknown']) + $cfg['meter_pct']];
}

// The level to stop the evening export at on the day $d: the latest plan for it, or before there is one what it
// would be for a battery that is no fuller than it needs to be. Null if it can't be worked out.
function stopLevel(array $cfg, DateTimeImmutable $d, ?bool $storm): ?int
{
	$q = store()->prepare('SELECT stop FROM plan WHERE day = ? ORDER BY made DESC LIMIT 1');
	$q->execute([$d->format('Y-m-d')]);
	$stop = $q->fetchColumn();
	if ($stop === false) {
		try { $n = needs($cfg, $d, $storm); } catch (Throwable $e) { $n = null; }
		if (!$n) return null;
		$stop = $n[4] + 2 * $cfg['evening_kw'] / $cfg['kwh_per_pct'];   // the house still needs 6pm to 8pm as well
	}
	return (int)min(100, ceil($stop));
}

// Tonight's stopping level. Recorded only: nothing here can reach the inverter.
function plan(array $cfg): int
{
	$now = time(); $d = new DateTimeImmutable('today');
	$eight = $d->setTime(20, 0)->getTimestamp(); $to = $d->modify('+1 day')->setTime(11, 0)->getTimestamp();
	if ($now >= $eight) { fwrite(STDERR, "too late: plans are made before 8pm\n"); return 1; }
	$r = fox($cfg)->query('SELECT ts, soc FROM fox_minute WHERE n > 0 AND soc IS NOT NULL ORDER BY ts DESC LIMIT 1')->fetch();
	if (!$r || $r[0] < $now - 600) { fwrite(STDERR, date('c') . " no plan: battery level is old or missing, so don't export\n"); return 1; }
	$soc = (float)$r[1];
	$storm = storm($cfg, $to);
	$n = needs($cfg, $d, $storm);
	if (!$n) { fwrite(STDERR, date('c') . " no plan: no weather forecast, so don't export\n"); return 1; }
	[$use, $spare, $solar, $reserve, $level] = $n;
	// only ever tightened during the evening
	$q = store()->prepare('SELECT MAX(level) FROM plan WHERE day = ?');
	$q->execute([$d->format('Y-m-d')]);
	$level = min(100, max($level, (float)$q->fetchColumn()));
	// getting there before 8pm leaves the house running on the battery for the rest, so stop that much higher
	$left = ($eight - max($now, $d->setTime(18, 0)->getTimestamp())) / 3600;
	$out = $cfg['export_kw'] / $cfg['kwh_per_pct']; $house = $cfg['evening_kw'] / $cfg['kwh_per_pct'];
	$h = min($left, max(0, ($soc - $level - $house * $left) / ($out - $house)));
	$stop = min(100, $level + $house * ($left - $h));
	store()->prepare('INSERT OR REPLACE INTO plan VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$d->format('Y-m-d'), $now, $soc, $use, $spare, $solar, $reserve, $storm === null ? null : (int)$storm, $level, $stop]);
	printf("%s battery %.0f%%: stop exporting at %.0f%% (needs %.0f%% at 8pm = %.0f reserve%s + %.1f overnight + %.1f margin + %s cloudy morning + %.0f meter)\n", date('c'), $soc, ceil($stop), ceil($level),
		$reserve, $storm === null ? ', storms unknown' : ($storm ? ', storms' : ''), $use, $spare, $solar === null ? $cfg['solar_unknown'] . ' (no fresh forecast)' : sprintf('%.1f', $solar), $cfg['meter_pct']);
	return 0;
}

function review(array $cfg): void
{
	// store every finished night not stored yet, up to a week back
	$have = store()->prepare('SELECT 1 FROM night WHERE day = ?');
	for ($i = 7; $i >= 1; $i--) {
		$d = new DateTimeImmutable("today -$i days"); $day = $d->format('Y-m-d');
		$a = $d->setTime(20, 0)->getTimestamp(); $b = $d->modify('+1 day')->setTime(11, 0)->getTimestamp(); $six = $d->modify('+1 day')->setTime(6, 0)->getTimestamp();
		$have->execute([$day]);
		if ($have->fetchColumn() || time() < $b) continue;
		$q = fox($cfg)->prepare('SELECT COUNT(*), MIN(soc), SUM(IF(ts < ?, b_chg, 0)) / 60000, SUM(IF(ts >= ? AND ts < ?, g_exp, 0)) / 60000, SUM(IF(ts < ?, g_imp, 0)) / 60000 FROM fox_minute WHERE n > 0 AND ts >= ? AND ts < ?');
		$q->execute([$six, $a + 1800, $six, $six, $a, $b]);
		[$n, $low, $chg, $exp, $imp] = $q->fetch();
		$q = fox($cfg)->prepare('SELECT soc FROM fox_minute WHERE n > 0 AND ts BETWEEN ? AND ? ORDER BY ts LIMIT 1');
		$q->execute([$a, $a + 600]);
		$soc8 = $q->fetchColumn();
		$w = weather($d, station($cfg, $a, $b));
		if ($n < 800 || $soc8 === false || !$w) continue;
		// 5 minute averages, as the past nights were judged by
		$q = fox($cfg)->prepare('SELECT AVG(load_p) / 1000 FROM fox_minute WHERE n > 0 AND load_p IS NOT NULL AND (ts >= ? AND ts < ? OR ts >= ? AND ts < ?) GROUP BY FLOOR(ts / 300)');
		$q->execute([$d->setTime(17, 0)->getTimestamp(), $d->modify('+1 day')->getTimestamp(), $six, $b]);
		$kw = array_map('floatval', $q->fetchAll(PDO::FETCH_COLUMN));
		store()->prepare('INSERT INTO night (day, soc8, low, hot, cold, clean, away) VALUES (?, ?, ?, ?, ?, ?, ?)')
			->execute([$day, $soc8, $low, $w[0], $w[1], (int)($chg < 1 && $exp < 2 && $imp < 1), (int)(count($kw) >= 120 && nobodyHome($kw))]);
	}
	echo "night        planned 8pm level  real 8pm  lowest  used (expected)  lowest if the plan had been followed\n";
	foreach (store()->query('SELECT p.day, p.level, p.use_pct, p.solar, n.soc8, n.low, n.clean, n.away FROM plan p LEFT JOIN night n ON n.day = p.day
		WHERE p.made = (SELECT MAX(made) FROM plan WHERE day = p.day) ORDER BY p.day DESC LIMIT 14') as $p) {
		if ($p['soc8'] === null) { printf("%s   %14.0f%%  not finished, or readings missing\n", $p['day'], $p['level']); continue; }
		$used = $p['soc8'] - $p['low'];
		printf("%s   %14.0f%%  %7.0f%%  %5.0f%%  %4.0f%% (%.0f%%)       %.0f%%%s%s\n", $p['day'], $p['level'], $p['soc8'], $p['low'], $used, $p['use_pct'] + $p['solar'], $p['level'] - $used, $p['clean'] ? '' : '   (exported, charged or imported overnight)', $p['away'] ? '   (nobody home?)' : '');
	}
}

// Everything the full cycle check needs to know about the coming week, per day. Throws if a source fails.
function week(array $cfg): array
{
	$at = "latitude={$cfg['lat']}&longitude={$cfg['lon']}&timezone=" . rawurlencode($cfg['tz']);
	$o = getJson("https://api.open-meteo.com/v1/forecast?$at&hourly=temperature_2m,weather_code,cape,precipitation_probability,shortwave_radiation"
		. '&daily=sunshine_duration,daylight_duration&timeformat=unixtime&forecast_days=7&past_days=14');
	$out = ['hour' => [], 'sun' => [], 'bom' => []];
	foreach ($o['hourly']['time'] as $i => $t) $out['hour'][$t] = array_map(fn($k) => $o['hourly'][$k][$i] ?? null,
		['temp' => 'temperature_2m', 'code' => 'weather_code', 'cape' => 'cape', 'rain' => 'precipitation_probability', 'rad' => 'shortwave_radiation']);
	foreach ($o['daily']['time'] as $i => $t) if (($s = $o['daily']['sunshine_duration'][$i]) !== null) $out['sun'][date('Y-m-d', $t)] = $s / $o['daily']['daylight_duration'][$i];
	if ($cfg['bom_grid']) {
		$b = getJson("https://api.bom.gov.au/apikey/v1/forecasts/daily/{$cfg['bom_grid']}?timezone=" . rawurlencode($cfg['tz']));
		foreach ($b['fcst']['daily'] ?? [] as $d) {
			$a = $d['atm']['surf_air'] ?? [];
			$out['bom'][date('Y-m-d', strtotime($d['date_utc']))] = ['rain' => $a['precip']['any_probability_percent'] ?? null, 'icon' => $a['weather']['icon_code'] ?? null];
		}
		if (!$out['bom']) throw new RuntimeException('no days in the BoM reply');
	}
	return $out;
}

// What stands in the way of a full cycle starting on the evening of $d, and the battery levels expected:
// no export that evening, topped up to 100% after midnight, not recharged that day, exported and run down
// to 'cycle_low' by 11am on day 2, then recharged on days 2 and 3 from the free power and the sun.
// $made = kW of solar per W/m2, $load = usual house load from 2pm to 8pm (kW).
function cycleFrom(array $cfg, array $w, DateTimeImmutable $d, float $made, float $load): array
{
	$no = []; $day = fn($n, $h = 0) => $d->modify("+$n days")->setTime($h, 0)->getTimestamp();
	$name = fn($n) => $d->modify("+$n days")->format('D');
	for ($n = 0; $n <= 3; $n++) {
		$storm = false; $known = 0; $rain = 0;
		for ($t = max($day($n), $day(0, 18)); $t < $day($n + 1); $t += 3600) {
			$h = $w['hour'][$t] ?? null;
			if (!$h || $h['code'] === null) continue;
			$known++; $rain = max($rain, $h['rain'] ?? 0);
			if ($h['code'] >= 95 || (($h['cape'] ?? 0) >= 1000 && ($h['rain'] ?? 0) >= 50)) $storm = true;
		}
		$b = $w['bom'][$d->modify("+$n days")->format('Y-m-d')] ?? null;
		if ($known < ($n ? 24 : 6) || ($cfg['bom_grid'] && ($b === null || $b['rain'] === null || $b['icon'] === null))) { $no[] = $name($n) . ' forecast missing'; continue; }
		$rain = max($rain, $b['rain'] ?? 0);
		if ($storm || in_array($b['icon'] ?? 0, [16, 19], true)) $no[] = $name($n) . ' storms';
		elseif ($rain > $cfg['cycle_rain']) $no[] = sprintf('%s %.0f%% chance of rain', $name($n), $rain);
		$sun = $w['sun'][$d->modify("+$n days")->format('Y-m-d')] ?? null;
		if ($n >= 2 && ($sun === null || $sun < $cfg['cycle_sun'])) $no[] = sprintf('%s sunny only %.0f%% of the day', $name($n), $sun * 100);
	}
	$night = array_filter(array_map(fn($h) => $w['hour'][$day(1, $cfg['cycle_start'] + $h)]['temp'] ?? null, [0, 1, 2]), fn($t) => $t !== null);
	if (!$night) return [$no ?: ['forecast missing'], null, null, null];
	if (max($night) > $cfg['cycle_night']) $no[] = sprintf('%.0f° while charging after midnight', max($night));
	// the recharge; hour temperatures warmed for the evening as the plan does
	$gain = function (int $n) use ($w, $day, $made, $load, $cfg) {
		$kwh = -6 * $load;
		for ($h = 14; $h < 20; $h++) $kwh += $made * ($w['hour'][$day($n, $h)]['rad'] ?? 0);
		return $kwh / $cfg['kwh_per_pct'];
	};
	$temps = array_filter(array_map(fn($h) => $h['temp'], $w['hour']), fn($t) => $t !== null);
	$bias = max(0, errors($cfg, 'openmeteo')['bias']);
	$cold = weather($d->modify('+2 days'), $temps); $hot = weather($d->modify('+2 days'), array_map(fn($t) => $t + $bias, $temps));
	if (!$cold) return [$no ?: ['forecast missing'], max($night), null, null];
	$top = fn($v) => max(0, min(90, $v));
	$low = $top($cfg['cycle_low'] + $cfg['cycle_free'] + $gain(2)) - predict($cfg, $hot[0], $cold[1])[0];
	$end = $top($low + $cfg['cycle_free'] + $gain(3));
	if ($low < $cfg['cycle_min']) $no[] = sprintf('only about %.0f%% left on %s morning', max(0, $low), $name(3));
	if ($end < 65) $no[] = sprintf('only about %.0f%% by 8pm on %s', $end, $name(3));
	return [$no, max($night), $low, $end];
}

// What the panels made from the sun there was (kW per W/m2) and the usual house load (kW), 2pm to 8pm over the last two weeks.
function made(array $cfg, array $w): ?array
{
	$pv = implode(' + ', array_map(fn($c) => "IFNULL($c, 0)", $cfg['arrays'])); $kw = $rad = $load = $n = 0;
	foreach (fox($cfg)->query("SELECT FLOOR(ts / 3600) * 3600 AS t, AVG($pv) / 1000, AVG(load_p) / 1000 FROM fox_minute WHERE n > 0 AND ts >= " . (time() - 14 * 86400) . ' GROUP BY t HAVING COUNT(*) >= 50') as [$t, $p, $l]) {
		if ((int)date('G', $t) < 14 || (int)date('G', $t) >= 20 || !isset($w['hour'][$t]['rad'])) continue;
		$kw += $p; $rad += $w['hour'][$t]['rad']; $load += $l; $n++;
	}
	return $n < 18 || $rad <= 0 ? null : [$kw / $rad, $load / $n];
}

// The next evening to start a full battery cycle, for the inverter to correct its battery %. A suggestion only.
function cycle(array $cfg): int
{
	$q = fox($cfg)->prepare('SELECT MAX(ts) FROM fox_minute WHERE n > 0 AND soc <= ? AND ts >= ?');
	$q->execute([$cfg['cycle_low'] + 3, time() - $cfg['cycle_days'] * 86400]);
	if ($t = $q->fetchColumn()) { echo date('c'), ' full cycle: not due, the battery was last run down on ', date('j M Y', $t), "\n"; return 0; }
	try { $w = week($cfg); } catch (Throwable $e) { fwrite(STDERR, date('c') . ' full cycle: no forecast, so no suggestion: ' . $e->getMessage() . "\n"); return 1; }
	if (!($m = made($cfg, $w))) { fwrite(STDERR, date('c') . " full cycle: too few readings to judge the recharge\n"); return 1; }
	echo date('c'), " full cycle, by the evening it would start:\n"; $best = null;
	for ($i = (int)date('G') < 18 ? 0 : 1; $i <= 3; $i++) {
		$d = new DateTimeImmutable("today +$i days");
		[$no, $night, $low, $end] = cycleFrom($cfg, $w, $d, ...$m);
		$v = fn($x, $u) => $x === null ? '?' : round($x) . $u;
		printf("  %-10s %s   (%s after midnight, recharge: %s on %s morning, %s that evening)\n", $d->format('D j M'), $no ? 'no: ' . implode(', ', $no) : 'GOOD',
			$v($night, '°'), $v($low, '%'), $d->modify('+3 days')->format('D'), $v($end, '%'));
		if (!$no) $best ??= $d;
	}
	if (!$best) { echo "  no suitable date yet\n"; return 0; }
	$f = fn($n) => $best->modify("+$n days")->format('D j M');
	printf("  suggestion: no export on %s, charge to 100%% from %dam, don't recharge on %s, export that evening and run down to %d%% by 11am on %s, recharge until %s\n",
		$f(0), $cfg['cycle_start'], $f(1), $cfg['cycle_low'], $f(2), $f(3));
	return 0;
}

if (defined('EVENING_TEST')) return;
switch ($argv[1] ?? '') {
case 'collect': exit(collect($cfg));
case 'solar': exit(solar($cfg));
case 'morning': morning($cfg); break;
case 'plan': exit(plan($cfg));
case 'review': review($cfg); break;
case 'tonight': tonight($cfg); break;
case 'cycle': exit(cycle($cfg));
case 'guide': exit(guide($cfg, array_slice($argv, 2)));
case 'accuracy':
	foreach (SOURCES as $s) {
		$e = errors($cfg, $s);
		printf("%s: %d evenings, correction %+.1f°, buffer %.1f°%s\n", $s, $e['n'], $e['bias'], $e['buffer'], $e['measured'] ? '' : ' (starting guesses)');
		foreach ($e['days'] as $day => $v) printf("  %s station was %.1f° %s\n", $day, abs($v), $v >= 0 ? 'warmer' : 'cooler');
	}
	break;
default: fwrite(STDERR, "usage: evening.php collect | solar | accuracy | tonight | morning | plan | review | cycle | guide\n"); exit(2);
}
