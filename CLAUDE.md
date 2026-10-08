# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

`rig` runs exercises: plain PHP scripts that drive a package's real code and show a person
what happened. It is installed as a dev dependency of the package being exercised and run
as `vendor/bin/rig`.

It is deliberately **not** a test runner, and the distinction decides most design
questions. A test asserts, runs unattended, produces a verdict, and must not touch
anything real. An exercise does the real thing — posts the message, calls the API — and
produces output for a person to read. Nothing in this package may grow an assertion API,
a pass/fail tally, or suite semantics. `Io::attempt()` sits at that line on purpose: it
reports what returned or what was thrown, and never judges it.

## Commands

```bash
composer check          # lint, analyse, test - what CI runs
composer test           # phpunit
composer analyse        # phpstan, level 10, against the 8.3-8.5 range in one pass
composer lint           # pint --test
composer format         # pint

./bin/rig               # the rig's own harness
./bin/rig output        # look at every shape of output Io can produce
vendor/bin/phpunit --filter=test_it_strips_matching_quotes
```

## The zero-dependency rule

`composer.json` requires `php` and nothing else, and it must stay that way.

The rig installs into the vendor directory of the package it exercises. Anything it
depends on lands there too — visible to that package's PHPStan, autoloadable by its code,
and able to satisfy a `use` statement the package never declared a dependency for. A rig
built on a console component or a framework would quietly break the one property that
makes a package's static analysis trustworthy.

This is why `Arguments` parses argv by hand, `Environment` parses `.env` by hand, and
`Io` writes escape codes by hand. Each is smaller than the dependency it replaces. If one
grows past that point, the answer is to make the feature smaller, not to add a package.

The same rule sets the PHP floor, and it is why that floor is `>=8.1` rather than the
current release: **a dev tool whose floor sits above the floor of the package depending on
it makes that floor untestable**, and some of the packages this exercises are consumed by
software that runs on whatever PHP its users happen to host. A consumer that pins
`config.platform.php` to its own floor makes that concrete rather than theoretical — the
pin is consulted before any constraint, so a package pinned below this floor cannot
install the rig at all, on any machine, and loses its harness rather than merely skipping
it.

Nothing in `src/` needs a later version: it parses, runs and prints identical output from
8.1 to 8.5, which the test matrix checks on every push. **`require-dev` has to reach the
floor too**, or the package cannot be developed on the version it claims — a contributor on
8.1 gets no vendor directory at all, not a degraded one. So `phpunit/phpunit` is
`^10.5 || ^12.0`, which takes 12 from 8.3 up, and `laravel/pint` is `^1.20`, the oldest
release that runs on 8.1. Both still resolve to the newest allowed version everywhere else.

**Extensions count as dependencies too.** `require` names no `ext-*`, so anything in
`src/` or `bin/rig` has to work in a PHP built without the optional ones. PHPStan will
not tell you — its stubs know every extension function — which is what the
`composer-require-checker` step in the `Zero dependencies` job is for; it names the
extension it guesses, so a failure says what to add. `Io::width()` counting with PCRE
rather than `mb_strlen()` is this rule rather than a micro-optimisation.

## Architecture

Five classes, each doing one thing:

| | |
|---|---|
| `Io` | the entire contract with an exercise script — the only class an exercise sees |
| `Arguments` | `rig [exercise] [--option[=value]]`, and nothing else |
| `Environment` | `.env` into `getenv()`; existing environment values win |
| `Exercises` | the `.php` files in the harness directory, and their `Exercise:` descriptions |
| `Runner` | resolve, then run — in a subprocess by default |

`Io` is the piece to be careful with. It is copied into the child process when the rig is
running somewhere the package has never heard of, so it must stay a single file with no
imports beyond `Throwable`.

**`stringify()` returns exactly one line, for every value it is given.** `value()` aligns a
label column and anything multi-line destroys it — not just the value's own line, but the
readability of everything printed after it. The array renderer was written for this reason;
the object branch then reintroduced it for throwables, whose `__toString()` is a whole stack
trace, and a multi-line string went the same way. Any new branch in `stringify()` inherits
the rule, and `test_no_value_ever_returns_a_newline` is what holds it.

The column has a second enemy: `strlen()` counts bytes, so a label or heading carrying
anything outside ASCII pads short and rules long. `attempt()` prints `✓` on every call, so
non-ASCII output is the ordinary case here rather than an exotic one. `width()` counts
characters with PCRE rather than `mb_strlen()`, because mbstring is an extension this
package would otherwise have to require - and requiring one to draw a rule under a heading
is the zero-dependency rule going soft.

The column's third enemy is that a fixed width is always wrong for somebody. A label that
fills `LABEL_WIDTH` keeps its line but loses the column, and several harnesses had walked
past that without noticing - the shape it ruins is a pair of figures printed to be read
against each other, which is the case the README opens with. `values()` aligns a group to
its own widest label instead, never narrower than `LABEL_WIDTH`, or aligning the group
would only move the raggedness. **`value()` is a group of one**, delegating to `values()`,
so the two cannot drift into different geometry.

### Why the environment file is withheld from an agent

`Runner::loadEnvironment()` skips the file entirely when `CLAUDECODE` is set, unless
`--agent-may-load-env` says otherwise. The file is written by the person who owns the
credentials and generally authorises the real effect, because that is how they run their
exercises; an agent inherits that authorisation without having made it. Withholding the
file is what lets an exercise's own safe default apply — a safe default is worth nothing
against a populated file that overrides it.

The check fails open on absence: no variable means ordinary behaviour, never "assume
human, proceed", so a rename upstream costs the guard rather than the safety. It covers
the file the rig loads and nothing else, which is why it is a layer rather than a
guarantee.

`RunnerTest` pins `CLAUDECODE` around every environment test. Without that the suite
passes when a person runs it and fails when an agent does, on identical code.

### Why a subprocess by default

Not speed. A fatal in an exercise cannot take the rig with it, the exit status is the
exercise's own, and `--php` can run the same exercise on any installed PHP. `--in-process`
exists for a debugger or a REPL.

The child receives the package's autoloader and, if that autoloader does not already
provide `Io` (it does whenever the rig is a dev dependency), the `Io` source file
directly. It receives nothing else — which is what keeps an undeclared dependency in the
package failing loudly instead of resolving against something the rig brought.

## Testing

PHPUnit, `tests/`, namespace `Hampel\Rig\Tests\`, one `#[CoversClass]` per test class and
snake_case `test_` methods. `Arguments`, `Environment` and `Exercises` are pure and are
tested directly. `Io` is tested by handing it a `php://memory` stream — which is why the
constructor takes one; `phpunit.xml` sets
`beStrictAboutOutputDuringTests`, and writing to `STDOUT` would bypass it.

`Runner` is tested for dispatch: the version, the usage text, the empty-harness
message, the listing, and the unknown-exercise error — every path that returns before
anything is started. `runIsolated()` and `runHere()` have no tests on purpose, because a
real subprocess and a real `require` are what a test can only fake dishonestly, and a
faked one asserts that the mock works.

`childScript()` is the exception, and it is the line that decides which of the two a method
falls on: it is **generated text rather than a process**, so it is pure, and the suite
reads what it produced. `var_export()` putting the package root into that source is what
keeps a path containing a quote from closing the string literal early — and the broken form
passes the suite and PHPStan alike, because without that test nothing in the toolchain ever
parses the generator's output. Anything else extracted from the run half inherits the same
treatment. `RunnerTest` necessarily drives the other four
classes, so it declares them with `#[UsesClass]`; without that,
`beStrictAboutCoverageMetadata` makes every one of its tests risky under coverage.

`harness/output.php` covers what a test could not tell you anyway — whether the output
reads well.

## Things that have to move together

Each of these is duplicated somewhere by necessity, and nothing catches the omission:

| changing | also change |
|---|---|
| the `php` constraint in `composer.json` | `phpVersion` min/max in `phpstan.neon`, the `php` matrix in `.github/workflows/tests.yml`, and the `require-dev` floors that exist to reach it — `phpunit/phpunit`'s `^10.5` branch and `laravel/pint`'s `^1.20` |
| adding a class to `src/` | the `require` fallback list in `bin/rig`, which loads all five by hand when nothing autoloaded them — a checkout with no vendor directory, since a package with no dependencies may legitimately have none |
| adding a dev-only file at the top level | `.gitattributes`, so it stays out of the dist archive |
| releasing | `Runner::VERSION`, which `--version` and the help title print, and `CHANGELOG.md` |

## Conventions

PSR-12 via Pint (`pint.json`), PHPStan level 10, and `declare(strict_types=1)` in every
file under `src/`, `tests/` and `bin/`.

Exercises are exempt, deliberately. `harness/output.php` carries no `declare`, because it
has to match the shape the README documents — an ordinary PHP script with a docblock and
nothing else. Adding ceremony there to satisfy a note here would make every exercise
anyone writes pay for it. Pint does not enforce the declare either way, so this is a
convention rather than a check.

Public documents — README, CHANGELOG — state facts and never name a private application,
an internal host, or an absolute path. Reasoning belongs in commit messages.

## Deliberately undocumented

Nothing, currently. `RIG_HARNESS` was here as an environment fallback for `--harness`;
it was removed before 1.0.0 because it had nowhere to live. `.env` is gitignored, so a
harness location set there configures one machine and is invisible to anyone else who
clones; a shell export is global to the shell for a setting that is per-package, and
silently hides the next package's `harness/`. A per-package setting that anyone else can
see would have to be committed somewhere - `composer.json`'s `extra`, or a file of the
rig's own - and that is a feature to design, not a fallback to leave lying around.
