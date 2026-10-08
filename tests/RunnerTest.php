<?php

declare(strict_types=1);

namespace Hampel\Rig\Tests;

use Hampel\Rig\Arguments;
use Hampel\Rig\Environment;
use Hampel\Rig\Exercises;
use Hampel\Rig\Io;
use Hampel\Rig\Runner;
use ParseError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The dispatch half of Runner: what it does before it decides to start anything.
 *
 * Running an exercise is deliberately not tested - a real subprocess and a real require
 * are the two things a test can only fake dishonestly, and faking them would assert that
 * the mock works. Everything here returns without touching either, which leaves the
 * messages a person meets when they get the command wrong, and those are worth pinning.
 *
 * The script handed to that subprocess is the exception, because it is generated text
 * rather than a process: pure, and wrong in a way nothing else in the toolchain can see.
 */
#[CoversClass(Runner::class)]
#[UsesClass(Arguments::class)]
#[UsesClass(Environment::class)]
#[UsesClass(Exercises::class)]
#[UsesClass(Io::class)]
class RunnerTest extends TestCase
{
    private string $root;

    /** @var resource */
    private $stream;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/rig-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/harness', recursive: true);

        $stream = fopen('php://memory', 'r+');
        $this->assertIsResource($stream);
        $this->stream = $stream;
    }

    protected function tearDown(): void
    {
        $harness = $this->root . '/harness';

        foreach (array_diff(scandir($harness) ?: [], ['.', '..']) as $entry) {
            unlink($harness . '/' . $entry);
        }

        rmdir($harness);
        rmdir($this->root);
    }

    private function rig(string ...$arguments): int
    {
        $argv = array_values(array_merge(['rig'], $arguments));

        return (new Runner(new Io(false, $this->stream)))->run($argv);
    }

    private function written(): string
    {
        rewind($this->stream);

        return (string) stream_get_contents($this->stream);
    }

    private function exercise(string $name, string $description = ''): void
    {
        $source = $description === ''
            ? '<?php'
            : "<?php\n\n/**\n * Exercise: {$description}\n */\n";

        file_put_contents($this->root . '/harness/' . $name . '.php', $source);
    }

    public function test_it_reports_its_version(): void
    {
        $this->assertSame(0, $this->rig('--version'));
        $this->assertStringContainsString(Runner::VERSION, $this->written());
    }

    /**
     * Once installed, usage is the only place an option can be discovered - the README is
     * a click away rather than a command away - so an option the code honours and the
     * usage text omits may as well not exist.
     */
    public function test_usage_lists_every_option_the_runner_honours(): void
    {
        $this->assertSame(0, $this->rig('--help'));

        $output = $this->written();

        $this->assertStringContainsString('vendor/bin/rig', $output);

        $options = ['--in-process', '--php', '--package', '--harness', '--env',
            '--agent-may-load-env', '--list', '--version', '--help'];

        foreach ($options as $option) {
            $this->assertStringContainsString($option, $output);
        }
    }

    public function test_an_empty_harness_says_so_rather_than_nothing(): void
    {
        $this->assertSame(0, $this->rig('--package=' . $this->root));
        $this->assertStringContainsString('No exercises here yet.', $this->written());
    }

    public function test_it_lists_what_it_finds_with_descriptions(): void
    {
        $this->exercise('send', 'post a real message.');
        $this->exercise('build');

        $this->assertSame(0, $this->rig('--package=' . $this->root));

        $output = $this->written();

        $this->assertStringContainsString('build', $output);
        $this->assertStringContainsString('send', $output);
        $this->assertStringContainsString('post a real message.', $output);
    }

    /**
     * The one path here that is a failure rather than a listing, so the exit status is
     * the part that matters: a typo has to be distinguishable from a run that worked.
     */
    public function test_an_unknown_exercise_is_an_error_naming_the_alternatives(): void
    {
        $this->exercise('send');

        $this->assertSame(1, $this->rig('nope', '--package=' . $this->root));

        $output = $this->written();

        $this->assertStringContainsString("No exercise 'nope'", $output);
        $this->assertStringContainsString('Available: send', $output);
    }

    public function test_list_wins_over_a_named_exercise(): void
    {
        $this->exercise('send');

        $this->assertSame(0, $this->rig('send', '--list', '--package=' . $this->root));
        $this->assertStringContainsString('send', $this->written());
    }

    /**
     * CLAUDECODE decides whether the environment file is loaded at all, and Claude Code
     * sets it in every shell it opens - so a suite that did not pin it would pass when a
     * person ran it and fail when an agent did, on identical code.
     *
     * @param  callable(): void  $assertions
     */
    private function withSession(?string $agent, callable $assertions): void
    {
        $restore = getenv('CLAUDECODE');

        $agent === null ? putenv('CLAUDECODE') : putenv('CLAUDECODE=' . $agent);

        try {
            $assertions();
        } finally {
            $restore === false ? putenv('CLAUDECODE') : putenv('CLAUDECODE=' . $restore);
        }
    }

    /**
     * --env is read before anything is dispatched, so --list is enough to observe it.
     * The variable is unset again either way: putenv outlives the test.
     *
     * @param  callable(string): void  $assertions
     */
    private function withEnvironmentFile(string $path, string $contents, callable $assertions): void
    {
        file_put_contents($path, $contents);

        try {
            $assertions($path);
        } finally {
            putenv('RIG_TEST_TOKEN');
            unset($_ENV['RIG_TEST_TOKEN']);
            unlink($path);
        }
    }

    public function test_a_relative_env_file_is_read_from_the_package(): void
    {
        $this->withSession(null, fn () => $this->withEnvironmentFile(
            $this->root . '/.env',
            "RIG_TEST_TOKEN=relative\n",
            function (): void {
                $this->assertSame(0, $this->rig('--list', '--package=' . $this->root));
                $this->assertSame('relative', getenv('RIG_TEST_TOKEN'));
            },
        ));
    }

    /**
     * An absolute path used to be concatenated onto the package, producing a path that
     * could not exist. A missing environment file is not an error, so the exercise ran
     * with none of its credentials and nothing said why.
     */
    public function test_an_absolute_env_file_is_taken_as_given(): void
    {
        $this->withSession(null, fn () => $this->withEnvironmentFile(
            sys_get_temp_dir() . '/rig-env-' . bin2hex(random_bytes(6)),
            "RIG_TEST_TOKEN=absolute\n",
            function (string $path): void {
                $this->assertSame(0, $this->rig('--list', '--package=' . $this->root, '--env=' . $path));
                $this->assertSame('absolute', getenv('RIG_TEST_TOKEN'));
            },
        ));
    }

    /**
     * The file belongs to whoever owns the credentials in it, and it says deliver because
     * that is how they run the exercises. An agent inherits that without having chosen it,
     * so it does not get the file at all - the exercise runs on its own defaults instead.
     */
    public function test_an_agent_session_does_not_get_the_environment_file(): void
    {
        $this->withSession('1', fn () => $this->withEnvironmentFile(
            $this->root . '/.env',
            "RIG_TEST_TOKEN=live-key\n",
            function (): void {
                $this->assertSame(0, $this->rig('--list', '--package=' . $this->root));
                $this->assertFalse(getenv('RIG_TEST_TOKEN'));
                $this->assertStringContainsString('Not loading', $this->written());
            },
        ));
    }

    public function test_an_agent_that_says_so_gets_the_environment_file(): void
    {
        $this->withSession('1', fn () => $this->withEnvironmentFile(
            $this->root . '/.env',
            "RIG_TEST_TOKEN=asked-for\n",
            function (): void {
                $this->assertSame(0, $this->rig('--list', '--package=' . $this->root, '--agent-may-load-env'));
                $this->assertSame('asked-for', getenv('RIG_TEST_TOKEN'));
            },
        ));
    }

    /**
     * Most packages have no environment file, and a warning about withholding one that was
     * never there would be printed by every exercise an agent ever ran.
     */
    public function test_nothing_is_said_when_there_is_no_environment_file_to_withhold(): void
    {
        $this->withSession('1', function (): void {
            $this->assertSame(0, $this->rig('--list', '--package=' . $this->root));
            $this->assertStringNotContainsString('Not loading', $this->written());
        });
    }

    /**
     * The child is handed generated source, and the package root goes into it as a string
     * literal. var_export() is what keeps a path containing a quote from closing that
     * literal early - interpolating it reads identically and produces source that cannot
     * parse, which breaks every subprocess run for anyone whose package sits under such a
     * path. Nothing else here would notice: the suite and PHPStan both pass on the broken
     * form, because neither of them ever reads what the generator wrote.
     *
     * Parsed in process rather than by shelling out to php -l, so the one test covering
     * the subprocess half still starts no subprocess.
     */
    public function test_the_generated_child_script_parses_whatever_the_package_path_contains(): void
    {
        $runner = new Runner(new Io(false, $this->stream));

        (new ReflectionProperty(Runner::class, 'root'))->setValue($runner, "/tmp/o'brien/pkg");

        $script = (new ReflectionMethod(Runner::class, 'childScript'))
            ->invoke($runner, "/tmp/o'brien/pkg/harness/probe.php");

        $this->assertIsString($script);

        try {
            $tokens = token_get_all($script, TOKEN_PARSE);
        } catch (ParseError $e) {
            $this->fail('the generated script does not parse: ' . $e->getMessage());
        }

        $this->assertNotSame([], $tokens);
    }
}
