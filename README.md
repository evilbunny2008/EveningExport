# EveningExport

Advises how much of a home battery to export each evening, so that enough is left for the aircon, the night and the
next morning. It uses weather and solar forecasts, what the house used on past nights, and the risk of storms.

**It only gives advice.** Nothing here can change a setting on the inverter.

    battery 90%: stop exporting at 68% (needs 66% at 8pm = 40 reserve + 20.5 overnight + 4.4 margin + 0.0 cloudy morning + 1 meter)

It can also suggest a good time for a full battery cycle (100% down to 5%, or 10% for batteries rated for less), which helps an inverter correct its
battery percentage, and give advice at each step while you do one.

## What it was made for

It was written for one house, and some of its times are fixed in the code:

- power is free, or cheap enough to charge from, between 11am and 2pm
- exports pay best between 6pm and 8pm
- the battery has to last until 11am the next day

If your plan has other hours, the code needs changing. The figures in `config.php.sample` are for a 42 kWh battery and a
5 kW inverter in a warm climate, so set your own.

## What you need

- PHP 8 on the command line, with `pdo_mysql` and `pdo_sqlite`
- [FoxESSDashboard](https://github.com/evilbunny2008/FoxESSDashboard) logging your inverter every minute: its database is
  where the battery, house and solar readings come from
- a [WeeWX](https://weewx.com) weather station with a MySQL or MariaDB database, to judge the forecasts and past nights by
- optional: Python 3.9 or later for `history.py`, and a FoxESS cloud API key
- optional: a [Solcast](https://solcast.com) hobbyist account, for the solar forecast

The weather comes from [Open-Meteo](https://open-meteo.com) and, in Australia, the Bureau of Meteorology.

`plan` learns from your own nights. It needs about 80 of them, not counting nights when the battery exported, charged or
imported a lot, or when nobody was home. Until then it says `not enough past nights`.

## Setting up

    git clone https://github.com/evilbunny2008/EveningExport.git
    cd EveningExport
    cp config.php.sample config.php
    mkdir data
    chown root:www-data config.php && chmod 640 config.php
    chown www-data: data && chmod 750 data

Then edit `config.php`. Each setting is explained there; these matter most:

| Setting | What it is |
|---|---|
| `lat`, `lon` | Where the forecast is for |
| `bom_grid` | The Bureau of Meteorology's grid square for your town, or `''` to leave it out |
| `weewx` | An account that can read the station's `archive` table. It needs nothing else |
| `fox_config` | Where the FoxESSDashboard `config.php` is |
| `arrays` | The database column each solar array is logged in |
| `battery` | `'au'` for the Australian version, rated for 100% discharge, or `'world'` (the default) for the one rated for 90%, which is never planned below 10%. Check your model's datasheet |
| `reserve`, `reserve_storm` | The least to have left at 11am, in %, normally and when storms are forecast. See [Choosing the reserves](#choosing-the-reserves) |
| `kwh_per_pct` | How much energy 1% of your battery holds: its size in kWh divided by 100, or less if you have measured it |
| `cycle_grid_charge`, `cycle_charge_kwh`, `cycle_price` | For the time and cost of charging to 100%: the charging power from the grid alone (kW), the energy 1% takes, and the price per kWh |
| `cycle_normal_min`, `cycle_normal_max` | The on-grid minimum and the maximum you normally keep the battery between |
| `cycle_schedule_min` | The lowest the battery goes while schedules are on in the FoxESS app, whatever the minimum is set to: 10% on the one this was written for. Above `cycle_low`, the guide says when to turn schedules off and on again. `0` if yours has no such limit |
| `export_hours` | Used by `guide`: when exports start being paid, when the best rate starts, and when the last paid hour ends. It fills the best hours first and starts earlier only if the battery won't be down in time. Leave it out for 6pm to 8pm only |
| `export_aim` | When the export should be done if possible. The start is chosen for this, but never before exports are paid; the end of the last paid hour is still when it has to stop |
| `export_max`, `export_solar` | The most the inverter puts out (kW), and the database column with its own panels: the battery only gets what the sun leaves |

For Solcast, `solcast_conf` is the path of a file like this, readable only by the user who runs `solar`:

    [Solcast]
    apikey = YOUR_KEY
    siteid1 = YOUR_FIRST_SITE
    siteid2 = YOUR_SECOND_SITE

Fetch the first forecast, which also creates the database with the right owner:

    sudo -u www-data ./evening.php collect

## Commands

| Command | What it does |
|---|---|
| `evening.php collect` | Stores the hourly temperature forecasts |
| `evening.php solar` | Stores the Solcast forecast. Uses one request for each array |
| `evening.php plan` | Works out tonight's stopping level and records it. Only before 8pm |
| `evening.php review` | Records how last night went, and lists plans next to what happened |
| `evening.php tonight` | When it should be cool enough to turn the aircon off |
| `evening.php morning` | When solar should take over from the battery |
| `evening.php accuracy` | How wrong each forecast has been |
| `evening.php cycle` | Suggests a date for a full battery cycle |
| `evening.php guide` | Advice for the full cycle under way |
| `history.py` | Downloads past readings from the FoxESS cloud. Run it without arguments for help. Its key is `apikey` under `[FoxESS]` in `/etc/fpm.conf`, or the file named in `FOX_CONF` |

Run them as the user that owns `data`, for example `sudo -u www-data ./evening.php plan`.

## Running it by itself

An example for `/etc/cron.d/evening-export`:

    40 */3 * * *     www-data /path/to/EveningExport/evening.php collect   >> /path/to/EveningExport/data/collect.log 2>&1
    50 5,11,17 * * * root     /path/to/EveningExport/evening.php solar     >> /path/to/EveningExport/data/solar.log 2>&1
    55 17 * * *      www-data /path/to/EveningExport/evening.php plan      >> /path/to/EveningExport/data/plan.log 2>&1
    30 18 * * *      www-data /path/to/EveningExport/evening.php plan      >> /path/to/EveningExport/data/plan.log 2>&1
    0,30 19 * * *    www-data /path/to/EveningExport/evening.php plan      >> /path/to/EveningExport/data/plan.log 2>&1
    10 11 * * *      www-data /path/to/EveningExport/evening.php review    >> /path/to/EveningExport/data/plan.log 2>&1
    20 16 * * *      www-data /path/to/EveningExport/evening.php cycle     >> /path/to/EveningExport/data/cycle.log 2>&1
    5-55/10 * * * *  www-data /path/to/EveningExport/evening.php guide log >> /path/to/EveningExport/data/guide.log 2>&1

`solar` runs as root here only because it reads the Solcast key. `guide log` writes nothing unless a cycle is under way.

## How the stopping level is worked out

The level needed at 8pm is the sum of:

- the reserve, which is higher when storms are forecast or that can't be checked
- what the house should use overnight, from past nights with similar weather
- a margin that would have covered 95% of past nights (`cover`)
- extra if tomorrow morning will be cloudier than the last week
- a little for the difference between the inverter's readings and the real meter

Later plans on the same evening can only raise the level, never lower it. If the battery reading or the weather forecast is
missing, there is no plan, and the advice is not to export.

### Choosing the reserves

`reserve` and `reserve_storm` are percentages, so the same setting lasts much longer on a big battery. Work yours out from
what still runs in a blackout, which is often only some circuits:

    hours = battery size in kWh x reserve / 100 / load in kW

| Battery | 40% left, using 0.5 kW | 60% left, using 0.5 kW |
|---|---|---|
| 14 kWh | 11 hours | 17 hours |
| 20 kWh | 16 hours | 24 hours |
| 40 kWh | 32 hours | 48 hours |

**With a smaller battery, keep a higher percentage,** above all in `reserve_storm`. With a large one, `reserve_storm` may not
need to be any higher than `reserve`.

Check your inverter's own limits too. Some have separate minimums for on grid and off grid. In a blackout the battery can
only run down to the off-grid one, so take that percentage off the reserve first.

## A full battery cycle

> **Warning:** near the end of a full cycle the battery is almost empty, so there is **no backup if the power goes out**.
> The smaller the battery, the longer it leaves you with next to nothing.
> Check that your battery's warranty and manual allow such a deep discharge. You do this at your own risk.

`cycle` looks for four days in a row without storms or much rain, a cool night for charging, and enough sun to recover:

1. First evening: no export
2. After midnight, while it is cool: charge to 100%
3. That day: leave it alone. In the evening, export and run it down to 5% by 11am (10% for a `'world'` battery)
4. Two days to recharge

When you have chosen a date, start the guide with the evening of step 1:

    ./evening.php guide start 2030-01-31
    ./evening.php guide          # what to do now
    ./evening.php guide stop     # call it off

It says what to change in the inverter's app and when, warns about storms, heat, unwanted charging and paid imports, and
at the end shows how much energy came out for each 1%.

## Privacy

`config.php` and `data/` are left out of git. They hold your location, passwords and usage, so keep them private.
Your location is sent to Open-Meteo and the Bureau of Meteorology, and your keys only to Solcast and FoxESS.

## Licence

Public domain, see [LICENSE](LICENSE).
