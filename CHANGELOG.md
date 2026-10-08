CHANGELOG
=========

1.2.0 (2026-10-08)
------------------

**Changed**

* the PHP floor is now 8.1, down from 8.3. The rig is a dev dependency of the package it
  exercises, so a floor above that package's own puts the harness out of reach of the
  versions that package claims to support — and a consumer that pins
  `config.platform.php` to its own floor could not install the rig at all, on any machine,
  losing its harness rather than merely skipping it. No code changed: `src/` already
  parsed, ran and printed identical output from 8.1 to 8.5, and the test matrix now covers
  all five
* `phpunit/phpunit` widens to `^10.5 || ^12.0`, so the suite can run at the new floor. An
  install on 8.3 or later still resolves 12. Neither change reaches a consumer's vendor
  directory — the rig still requires `php` and nothing else

1.1.0 (2026-08-27)
------------------

**Added**

* `Io::values()`, which takes a group of labels and values and aligns them to the group's
  own widest label. `value()` pads to a fixed column, so a label of 14 characters or more
  keeps its line but loses the column, and a run of them lands at ragged indents — worst
  for exactly the pair of figures an exercise prints to be read against each other. A
  group's column is never narrower than `value()`'s, so short labels read identically to
  the `value()` calls around them and a long one widens the group rather than dropping out
  of it. `value()` is unchanged, and is now a group of one

**Documentation**

* the README lists what `$io` offers, and says where `value()`'s column ends. Two of the
  methods were shown by example and the rest left to be found in the source

1.0.0 (2026-08-27)
------------------

First stable release. The command-line options and the `Io` methods an exercise uses
are the public API from here.

**Fixed**

* `Io::value()` and `Io::title()` counted bytes rather than characters, so a label or
  heading containing anything outside ASCII padded short and ruled long
* the description shown in the listing included the docblock terminator when the
  docblock was written on one line

**Removed**

* `RIG_HARNESS`, an undocumented environment fallback for `--harness`

0.2.0 (2026-08-22)
------------------

**Changed**

* the environment file is no longer loaded when `CLAUDECODE` is set — the variable Claude
  Code exports into every shell it opens. The file is written by whoever owns the
  credentials in it and generally authorises the real effect, because that is how they run
  their own exercises; an agent inherits that authorisation without having made the
  decision. The exercise still runs, on whatever defaults its own code chooses. With the
  variable absent nothing changes

**Added**

* `--agent-may-load-env`, which loads the file regardless, for an agent that has been asked
  to do the real thing

0.1.2 (2026-08-20)
------------------

**Fixed**

* `Io::stringify()` given a `Throwable` rendered its `__toString()` — message, file, line
  and the full stack trace — into `value()`'s aligned column. It now renders the class and
  the message, the way `attempt()` does
* `Io::stringify()` returns a single line for every value. A line break, carriage return or
  tab in a string, in a `Stringable`, or in a throwable's message is shown as an escape
* `Io::value()` given a label of 14 characters or more emitted no separator between the
  label and the value. Shorter labels are padded as before

0.1.1 (2026-08-19)
------------------

**Fixed**

* `--env=<file>` given an absolute path was concatenated onto the package, so the file was
  never found. A missing environment file is not an error, so the exercise ran with none of
  its credentials set and nothing said why. An absolute path is now taken as given, the
  same way `--harness` already treated one

**Documentation**

* the recommended `.gitignore` block for a package with a harness now covers `.env.*` as
  well as `.env`, keeping `.env.example`, because `--env=` invites variants such as
  `.env.staging` that the previous advice left tracked

0.1.0 (2026-08-19)
------------------

First release.

* `vendor/bin/rig` lists and runs exercises from a package's `harness/` directory
* exercises are plain PHP scripts, handed one variable: `$io`
* `Io` — `title()`, `line()`, `info()`, `success()`, `warn()`, `error()`, `value()`,
  `attempt()`, `write()` and `stringify()`
* `attempt()` reports what a callable returned or what it threw, and asserts nothing
* each exercise runs in a fresh PHP process by default
* `--in-process`, `--php`, `--package`, `--harness`, `--env`, `--list`, `--version`, `--help`
* `.env` beside the package is loaded into `getenv()`; values already set in the
  environment take precedence
* requires PHP 8.3 or later, and no other package
