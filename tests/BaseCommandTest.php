<?php

declare(strict_types=1);

namespace BuiltNorth\CLI\Tests;

use BuiltNorth\CLI\BaseCommand;
use BuiltNorth\CLI\Commands\ConfigureCommand;
use BuiltNorth\CLI\Commands\GenerateCommand;
use BuiltNorth\CLI\Commands\PostTypeSwitchCommand;
use BuiltNorth\CLI\Commands\SetupBnProjectCommand;
use BuiltNorth\CLI\Commands\SetupCommand;
use BuiltNorth\CLI\Tests\Support\CliTestCase;
use BuiltNorth\CLI\Tests\Support\TempDirectory;
use WP_CLI\ExitException;

final class BaseCommandTest extends CliTestCase
{
	private TempDirectory $tmp;

	private string $original_cwd;

	public function setUp(): void
	{
		parent::setUp();
		$this->tmp          = new TempDirectory();
		$this->original_cwd = (string) getcwd();
	}

	public function tearDown(): void
	{
		chdir($this->original_cwd);
		$this->tmp->remove();
		parent::tearDown();
	}

	// ---------------------------------------------------------------------
	// get_registration_args
	// ---------------------------------------------------------------------

	/**
	 * @return array<string, array{class-string<BaseCommand>, array<string, string>}>
	 */
	public static function registration_args(): array
	{
		return [
			'configure (needs WP)'         => [ConfigureCommand::class, ['shortdesc' => 'Configure WordPress for BuiltNorth projects']],
			'generate (needs WP)'          => [GenerateCommand::class, ['shortdesc' => 'Generate test content for development']],
			'post-type-switch (needs WP)'  => [PostTypeSwitchCommand::class, ['shortdesc' => 'Convert posts from one post type to another']],
			'setup (before WP load)'       => [SetupCommand::class, ['shortdesc' => 'Standard WordPress project setup', 'when' => 'before_wp_load']],
			'setup-bn-project (before WP)' => [SetupBnProjectCommand::class, ['shortdesc' => 'BuiltNorth project setup', 'when' => 'before_wp_load']],
		];
	}

	/**
	 * @dataProvider registration_args
	 *
	 * @param class-string<BaseCommand> $class
	 * @param array<string, string>     $expected
	 */
	public function test_registration_args_reflect_wp_requirement(string $class, array $expected): void
	{
		$this->assertSame($expected, (new $class())->get_registration_args());
	}

	// ---------------------------------------------------------------------
	// find_file
	// ---------------------------------------------------------------------

	public function test_find_file_prefers_current_directory(): void
	{
		mkdir($this->tmp->path('project'));
		file_put_contents($this->tmp->path('project/.env.example'), 'cwd');
		file_put_contents($this->tmp->path('.env.example'), 'parent');
		chdir($this->tmp->path('project'));

		$this->assertSame($this->tmp->path('project/.env.example'), $this->invoke($this->command(), 'find_file', ['.env.example']));
	}

	public function test_find_file_falls_back_to_parent_directory(): void
	{
		mkdir($this->tmp->path('project'));
		file_put_contents($this->tmp->path('.shared.example.txt'), 'parent');
		chdir($this->tmp->path('project'));

		$this->assertSame($this->tmp->path('.shared.example.txt'), $this->invoke($this->command(), 'find_file', ['.shared.example.txt']));
	}

	public function test_find_file_returns_false_when_missing_everywhere(): void
	{
		mkdir($this->tmp->path('project'));
		chdir($this->tmp->path('project'));

		$this->assertFalse($this->invoke($this->command(), 'find_file', ['does-not-exist.txt']));
	}

	// ---------------------------------------------------------------------
	// copy_template
	// ---------------------------------------------------------------------

	public function test_copy_template_applies_every_replacement(): void
	{
		chdir($this->tmp->path());
		file_put_contents('.env.example', "DB=project-name\nURL=https://project-name.example.test\nKEEP=1\n");

		$this->invoke($this->command(), 'copy_template', ['.env.example', '.env', ['project-name' => 'acme', 'KEEP' => 'KEPT']]);

		$this->assertSame("DB=acme\nURL=https://acme.example.test\nKEPT=1\n", file_get_contents($this->tmp->path('.env')));
		$this->assertStringContainsString('Success: Created .env', $this->logger->stdout);
	}

	public function test_copy_template_without_replacements_copies_verbatim(): void
	{
		chdir($this->tmp->path());
		file_put_contents('tpl.txt', 'unchanged project-name');

		$this->invoke($this->command(), 'copy_template', ['tpl.txt', 'out.txt']);

		$this->assertSame('unchanged project-name', file_get_contents($this->tmp->path('out.txt')));
	}

	public function test_copy_template_errors_when_template_missing(): void
	{
		chdir($this->tmp->path());

		$this->expectException(ExitException::class);
		try {
			$this->invoke($this->command(), 'copy_template', ['missing.example', 'out.txt']);
		} finally {
			$this->assertStringContainsString('Error: Template file not found: missing.example', $this->logger->stderr);
			$this->assertFileDoesNotExist($this->tmp->path('out.txt'));
		}
	}

	public function test_with_path_hands_the_callers_path_to_the_shell(): void
	{
		$previous = getenv('PATH');
		putenv('PATH=/opt/example/bin:/usr/bin:/bin');

		try {
			$command = $this->invoke($this->command(), 'with_path', ['echo "$PATH"']);
		} finally {
			putenv('PATH=' . $previous);
		}

		// Run it the way WP_CLI::launch does when $_ENV is empty: no PATH set.
		$output = shell_exec('env -i /bin/sh -c ' . escapeshellarg($command));

		$this->assertSame('/opt/example/bin:/usr/bin:/bin', trim((string) $output));
	}

	public function test_with_path_hands_the_callers_home_to_the_shell(): void
	{
		$previous = getenv('HOME');
		putenv('HOME=/Users/example');

		try {
			$command = $this->invoke($this->command(), 'with_path', ['echo "$HOME"']);
		} finally {
			putenv('HOME=' . $previous);
		}

		// No HOME in the child (as WP_CLI::launch runs it) would make tools such as gh
		// write their state into the project folder.
		$output = shell_exec('env -i /bin/sh -c ' . escapeshellarg($command));

		$this->assertSame('/Users/example', trim((string) $output));
	}

	// ---------------------------------------------------------------------
	// site_url
	// ---------------------------------------------------------------------

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function camp_env_files(): array
	{
		return [
			'https by default' => ["SITE_NAME=acme\nSITE_HOST=acme.orb.local\n", 'https://acme.orb.local'],
			'SITE_HTTPS=off'   => ["SITE_HOST=localhost:8080\nSITE_HTTPS=off\n", 'http://localhost:8080'],
			'quoted values'    => ["SITE_HOST=\"acme.orb.local\"\nSITE_HTTPS='off'\n", 'http://acme.orb.local'],
		];
	}

	/**
	 * The URL WordPress is installed under comes from camp's .env.
	 *
	 * @dataProvider camp_env_files
	 */
	public function test_site_url_reads_camps_env(string $env, string $expected): void
	{
		file_put_contents($this->tmp->path('.env'), $env);
		chdir($this->tmp->path());

		$this->assertSame($expected, $this->invoke($this->command(), 'site_url'));
	}

	/**
	 * Without a host there is no URL to install WordPress under: stop rather
	 * than install with "https://".
	 */
	public function test_site_url_errors_without_site_host(): void
	{
		file_put_contents($this->tmp->path('.env'), "SITE_NAME=acme\nSITE_HOST=\n");
		chdir($this->tmp->path());

		$this->expectException(ExitException::class);
		try {
			$this->invoke($this->command(), 'site_url');
		} finally {
			$this->assertStringContainsString('No SITE_HOST in .env', $this->logger->stderr);
		}
	}

	// ---------------------------------------------------------------------
	// redact_secrets
	// ---------------------------------------------------------------------

	/**
	 * exec() prints the command in debug and error output: passwords must not
	 * appear there, whether bare or quoted by escapeshellarg (embedded quotes
	 * included), while the rest of the command stays readable.
	 */
	public function test_redact_secrets_hides_every_password_value(): void
	{
		$quoted = sprintf(
			'camp wp core install --url=%s --admin_user=%s --admin_password=%s --admin_email=%s --skip-email',
			escapeshellarg('https://acme.orb.local'),
			escapeshellarg('admin'),
			escapeshellarg("it's a secret"),
			escapeshellarg('admin@example.com')
		);

		$shown = $this->invoke($this->command(), 'redact_secrets', [$quoted]);

		$this->assertSame(
			"camp wp core install --url='https://acme.orb.local' --admin_user='admin' --admin_password=*** --admin_email='admin@example.com' --skip-email",
			$shown
		);

		$this->assertSame(
			'wp user create bob bob@example.com --password=*** --role=editor',
			$this->invoke($this->command(), 'redact_secrets', ['wp user create bob bob@example.com --password=hunter2 --role=editor'])
		);
	}

	private function command(): BaseCommand
	{
		return new class () extends BaseCommand {
			protected function get_shortdesc()
			{
				return 'test';
			}
		};
	}
}
