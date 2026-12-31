#!/usr/bin/env python3
"""Download past inverter readings from the FoxESS cloud into data/history.sqlite. Reads only.

  history.py access            how many requests are left today
  history.py vars              names of the readings the inverter offers
  history.py get FROM TO       fetch each day (YYYY-MM-DD, both included); days already held are skipped
"""
import configparser, hashlib, json, os, sqlite3, sys, time, urllib.request
from datetime import date, datetime, timedelta
from zoneinfo import ZoneInfo

HERE = os.path.dirname(os.path.abspath(__file__))
CONF = os.environ.get('FOX_CONF', '/etc/fpm.conf')   # [FoxESS] apikey= ; read here, never copied
TZ = ZoneInfo('Australia/Sydney')
VARS = ['loadsPower', 'pvPower', 'generationPower', 'feedinPower', 'gridConsumptionPower', 'meterPower2',
        'batChargePower', 'batDischargePower', 'SoC', 'batTemperature', 'ambientTemperation']
# Only these paths can be called, so this script can never change a setting.
READ_PATHS = {'/op/v0/user/getAccessCount', '/op/v0/device/variable/get', '/op/v0/device/list', '/op/v0/device/history/query'}


class ApiError(Exception):
    pass


def call(path, body=None):
    assert path in READ_PATHS
    c = configparser.ConfigParser(allow_no_value=True)
    c.read(CONF)
    key = (c.get('FoxESS', 'apikey', fallback='') or '').strip()
    if not key:
        raise ApiError('no FoxESS API key in ' + CONF)
    ts = str(int(time.time() * 1000))
    # the signature wants the two characters \r and \n, not a real line break
    sig = hashlib.md5((path + r'\r\n' + key + r'\r\n' + ts).encode()).hexdigest()
    req = urllib.request.Request('https://www.foxesscloud.com' + path, data=None if body is None else json.dumps(body).encode(), headers={
        'Token': key, 'Timestamp': ts, 'Signature': sig, 'Lang': 'en', 'Timezone': str(TZ),
        'Content-Type': 'application/json', 'User-Agent': 'Mozilla/5.0'})
    with urllib.request.urlopen(req, timeout=60) as r:
        d = json.load(r)
    if d.get('errno') != 0:
        raise ApiError(f"error {d.get('errno')}: {d.get('msg')}")
    return d.get('result')


def store():
    db = sqlite3.connect(os.path.join(HERE, 'data', 'history.sqlite'))
    db.execute('CREATE TABLE IF NOT EXISTS reading (ts INTEGER NOT NULL, var TEXT NOT NULL, value REAL, PRIMARY KEY (ts, var)) WITHOUT ROWID')
    db.execute('CREATE TABLE IF NOT EXISTS day (day TEXT PRIMARY KEY, n INTEGER NOT NULL, fetched INTEGER NOT NULL)')
    return db


def get(first, last):
    devices = call('/op/v0/device/list', {'pageSize': 100, 'currentPage': 1})['data']
    if len(devices) != 1:
        raise ApiError(f'expected one inverter, found {len(devices)}')
    sn = devices[0]['deviceSN']
    db = store()
    held = {r[0] for r in db.execute('SELECT day FROM day')}
    d = last
    while d >= first:
        if d.isoformat() not in held:
            time.sleep(1.5)
            a = datetime(d.year, d.month, d.day, tzinfo=TZ)
            n = d + timedelta(days=1)
            b = datetime(n.year, n.month, n.day, tzinfo=TZ)
            # changeover days are 25 hours long and a request may cover at most 24
            rows, t, end = {}, int(a.timestamp()), int(b.timestamp())
            while t < end:
                u = min(t + 86400, end)
                res = call('/op/v0/device/history/query', {'sn': sn, 'variables': VARS, 'begin': t * 1000, 'end': u * 1000 - 1})
                for s in (res or [{}])[0].get('datas') or []:
                    for p in s.get('data') or []:
                        ts = int(datetime.strptime(p['time'][:19] + p['time'][-5:], '%Y-%m-%d %H:%M:%S%z').timestamp())
                        if isinstance(p.get('value'), (int, float)):
                            rows[ts, s['variable']] = p['value']
                t = u
                if t < end:
                    time.sleep(1.5)
            with db:
                db.executemany('INSERT OR REPLACE INTO reading VALUES (?, ?, ?)', [(k[0], k[1], v) for k, v in rows.items()])
                if d < datetime.now(TZ).date():
                    db.execute('INSERT INTO day VALUES (?, ?, ?)', (d.isoformat(), len(rows), int(time.time())))
            print(d, len(rows), flush=True)
        d -= timedelta(days=1)


if __name__ == '__main__':
    a = sys.argv[1:]
    try:
        if a == ['access']:
            print(call('/op/v0/user/getAccessCount'))
        elif a == ['vars']:
            print(' '.join(next(iter(v)) for v in call('/op/v0/device/variable/get')))
        elif len(a) == 3 and a[0] == 'get':
            get(date.fromisoformat(a[1]), date.fromisoformat(a[2]))
        else:
            sys.exit(__doc__)
    except (ApiError, OSError) as e:
        sys.exit(f'history.py: {e}')
