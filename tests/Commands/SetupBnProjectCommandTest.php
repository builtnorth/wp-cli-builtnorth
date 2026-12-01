<?php

declare(strict_types=1);

namespace BuiltNorth\CLI\Tests\Commands;

use BuiltNorth\CLI\Commands\SetupBnProjectCommand;
use BuiltNorth\CLI\Tests\Support\CliTestCase;
use BuiltNorth\CLI\Tests\Support\TempDirectory;
use WP_CLI\ExitException;
use WP_CLI\ProcessRun;

final class SetupBnProjectCommandTest extends CliTestCase
{
	private TempDirectory $tmp;

	private SetupBnProjectCommand $command;

	public function setUp(): void
	{
		parent::setUp();
		$this->tmp     = new TempDirectory();
		$this->command = new SetupBnProjectCommand();
	}

	public function tearDown(): void
	{
		$this->tmp->remove();
		parent::tearDown();
	}

	// ---------------------------------------------------------------------
	// sanitize_site_name
	// ---------------------------------------------------------------------

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function site_names(): array
	{
		return [
			'spaces to hyphens'    => ['My Project', 'my-project'],
			'already slug'         => ['acme', 'acme'],
			'mixed case'           => ['AcMe Site', 'acme-site'],
			'empty'                => ['', ''],
			'apostrophe'           => ["Bob's Shop", 'bob-s-shop'],
			'outer spaces'         => [' Acme ', 'acme'],
			'ampersand'            => ['Smith & Sons', 'smith-sons'],
			'non-ASCII letters'    => ['Café Ünïcødé', 'caf-n-c-d'],
			'existing hyphens kept' => ['Big-Box Store', 'big-box-store'],
		];
	}

	/**
	 * @dataProvider site_names
	 */
	public function test_sanitize_site_name(string $input, string $expected): void
	{
		$this->assertSame($expected, $this->invoke($this->command, 'sanitize_site_name', [$input]));
	}

	// ---------------------------------------------------------------------
	// collect_setup_info (all values passed as flags, so no prompts)
	// ---------------------------------------------------------------------

	public function test_collect_setup_info_from_flags(): void
	{
		$config = $this->invoke($this->command, 'collect_setup_info', [[
			'name'     => 'My Project',
			'username' => 'boss',
			'password' => 'secret',
			'email'    => 'boss@example.com',
		]]);

		$this->assertSame([
			'sitename_original' => 'My Project',
			'sitename'          => 'my-project',
			'username'          => 'boss',
			'password'          => 'secret',
			'email'             => 'boss@example.com',
			'skip_content'      => false,
			'skip_media'        => false,
		], $config);
	}

	public function test_collect_setup_info_skip_wordpress_omits_credentials(): void
	{
		$config = $this->invoke($this->command, 'collect_setup_info', [[
			'name'           => 'Acme',
			'skip-wordpress' => true,
		]]);

		$this->assertSame([
			'sitename_original' => 'Acme',
			'sitename'          => 'acme',
			'skip_content'      => false,
			'skip_media'        => false,
		], $config);
	}

	public function test_image_tokens_php_is_valid_php_using_the_token_pattern(): void
	{
		$php = SetupBnProjectCommand::image_tokens_php();

		$file = tempnam(sys_get_temp_dir(), 'tokens');
		file_put_contents($file, "<?php\n" . $php);
		exec('php -l ' . escapeshellarg($file) . ' 2>&1', $output, $code);
		unlink($file);

		$this->assertSame(0, $code, implode("\n", $output));
		$this->assertStringContainsString(var_export(\BuiltNorth\CLI\Utils\StarterImageTokens::PATTERN, true), $php);
		$this->assertStringContainsString(var_export(\BuiltNorth\CLI\Utils\StarterImageTokens::ID_PATTERN, true), $php);
		$this->assertStringContainsString("\$wpdb->update(", $php);
	}

	public function test_starter_option_commands_pass_each_value_as_json(): void
	{
		$commands = SetupBnProjectCommand::starter_option_commands([
			'kitaris_site_policies' => ['privacy_page' => '12', 'note' => "It's {{x}}"],
			'default_comment_status' => 'closed',
			'posts_per_page'         => 10,
		]);

		$this->assertSame(
			"camp wp option update 'kitaris_site_policies' '{\"privacy_page\":\"12\",\"note\":\"It'\\''s {{x}}\"}' --format=json",
			$commands['kitaris_site_policies']
		);
		$this->assertSame("camp wp option update 'default_comment_status' '\"closed\"' --format=json", $commands['default_comment_status']);
		$this->assertSame("camp wp option update 'posts_per_page' '10' --format=json", $commands['posts_per_page']);
	}

	/**
	 * Every `$this->method(` the command calls is a method of the class, so a
	 * step the install reaches only on a real site can't call nothing.
	 */
	public function test_every_method_the_command_calls_exists(): void
	{
		$source = (string) file_get_contents((new \ReflectionClass(SetupBnProjectCommand::class))->getFileName());
		preg_match_all('/\$this->([a-zA-Z_][a-zA-Z0-9_]*)\(/', $source, $matches);

		foreach (array_unique($matches[1]) as $method) {
			$this->assertTrue(method_exists(SetupBnProjectCommand::class, $method), "SetupBnProjectCommand calls missing method {$method}()");
		}
	}

	public function test_admin_display_name_is_the_site_name_and_team(): void
	{
		$this->assertSame('Acme Co Team', SetupBnProjectCommand::admin_display_name(' Acme Co '));
	}

	public function test_privacy_policy_php_is_valid_php_that_publishes_the_page_once(): void
	{
		$php = SetupBnProjectCommand::privacy_policy_php(3);

		$file = tempnam(sys_get_temp_dir(), 'privacy');
		file_put_contents($file, "<?php\n" . $php);
		exec('php -l ' . escapeshellarg($file) . ' 2>&1', $output, $code);
		unlink($file);

		$this->assertSame(0, $code, implode("\n", $output));
		$this->assertStringContainsString("get_post_field('post_content', 3)", $php);
		$this->assertStringContainsString("strpos(\$content, 'wp:template-part') === false", $php);
		$this->assertStringContainsString('{"slug":"hero-compliance"}', $php);
		$this->assertStringContainsString("'post_status' => 'publish'", $php);
	}

	public function test_collect_setup_info_reads_the_skip_import_flags(): void
	{
		$config = $this->invoke($this->command, 'collect_setup_info', [[
			'name'           => 'Acme',
			'skip-wordpress' => true,
			'skip-content'   => true,
			'skip-media'     => true,
		]]);

		$this->assertTrue($config['skip_content']);
		$this->assertTrue($config['skip_media']);
	}

	// ---------------------------------------------------------------------
	// update_theme_metadata
	// ---------------------------------------------------------------------

	public function test_update_theme_metadata_rewrites_style_package_and_composer(): void
	{
		$theme = $this->tmp->path('my-theme');
		mkdir($theme);
		file_put_contents($theme . '/style.css', "/*\nTheme Name: Compass\nAuthor: BuiltNorth\nText Domain: compass\nVersion: 1.0\n*/\n");
		file_put_contents($theme . '/package.json', json_encode([
			'name'       => 'compass',
			'version'    => '1.0.0',
			'repository' => ['type' => 'git', 'url' => 'https://example.test/compass.git'],
		]));
		file_put_contents($theme . '/composer.json', json_encode([
			'name'         => 'builtnorth/compass',
			'type'         => 'wordpress-theme',
			'repositories' => [['type' => 'vcs', 'url' => 'https://example.test']],
			'support'      => ['issues' => 'https://example.test/issues'],
			'homepage'     => 'https://example.test',
		]));

		$this->capture_output(fn () => $this->invoke($this->command, 'update_theme_metadata', [$theme, 'my-cool-theme']));

		$this->assertSame(
			"/*\nTheme Name: My Cool Theme\nAuthor: BuiltNorth\nText Domain: my-cool-theme\nVersion: 1.0\n*/\n",
			file_get_contents($theme . '/style.css')
		);

		$package = json_decode((string) file_get_contents($theme . '/package.json'), true);
		$this->assertSame(['name' => 'my-cool-theme', 'version' => '1.0.0'], $package);
		$this->assertStringEndsWith("}\n", (string) file_get_contents($theme . '/package.json'));

		$composer = json_decode((string) file_get_contents($theme . '/composer.json'), true);
		$this->assertSame([
			'name'         => 'custom/my-cool-theme',
			'type'         => 'wordpress-theme',
			'repositories' => [['type' => 'composer', 'url' => 'https://raw.githubusercontent.com/builtnorth/registry/main']],
		], $composer);

		$this->assertStringContainsString('Success: Theme metadata updated', $this->logger->stdout);
	}

	public function test_update_theme_metadata_tolerates_missing_files(): void
	{
		$theme = $this->tmp->path('bare-theme');
		mkdir($theme);

		$this->capture_output(fn () => $this->invoke($this->command, 'update_theme_metadata', [$theme, 'bare']));

		$this->assertSame(['.', '..'], scandir($theme));
		$this->assertStringContainsString('Success: Theme metadata updated', $this->logger->stdout);
	}

	public function test_update_theme_metadata_leaves_unparseable_json_untouched(): void
	{
		$theme = $this->tmp->path('broken-theme');
		mkdir($theme);
		file_put_contents($theme . '/package.json', '{not json');
		file_put_contents($theme . '/composer.json', '');

		$this->capture_output(fn () => $this->invoke($this->command, 'update_theme_metadata', [$theme, 'broken']));

		$this->assertSame('{not json', file_get_contents($theme . '/package.json'));
		$this->assertSame('', file_get_contents($theme . '/composer.json'));
	}

	// ---------------------------------------------------------------------
	// get_project_name / create_project_theme
	// ---------------------------------------------------------------------

	public function test_get_project_name_reads_the_compose_name(): void
	{
		file_put_contents($this->tmp->path('compose.yaml'), "name: client-site\nservices:\n");

		$this->assertSame('client-site', $this->in_tmp(fn () => $this->invoke($this->command, 'get_project_name')));
	}

	public function test_get_project_name_ignores_a_trailing_comment(): void
	{
		file_put_contents($this->tmp->path('compose.yaml'), "name: client-site # camp site name\nservices:\n");

		$this->assertSame('client-site', $this->in_tmp(fn () => $this->invoke($this->command, 'get_project_name')));
	}

	public function test_get_project_name_defaults_without_compose_file(): void
	{
		$this->assertSame('custom-theme', $this->in_tmp(fn () => $this->invoke($this->command, 'get_project_name')));
	}

	public function test_create_project_theme_never_overwrites_an_existing_theme(): void
	{
		file_put_contents($this->tmp->path('compose.yaml'), "name: client-site\n");
		mkdir($this->tmp->path('wp-content/themes/client-site'), 0755, true);
		file_put_contents($this->tmp->path('wp-content/themes/client-site/style.css'), 'keep');

		$this->expectException(\WP_CLI\ExitException::class);

		try {
			$this->in_tmp(fn () => $this->invoke($this->command, 'create_project_theme'));
		} finally {
			$this->assertSame('keep', file_get_contents($this->tmp->path('wp-content/themes/client-site/style.css')));
		}
	}

	// ---------------------------------------------------------------------
	// start_site
	// ---------------------------------------------------------------------

	/**
	 * Without compose.yaml the site is new: camp creates it under the escaped
	 * site name, and the "created" flag lets setup replace camp's blank install
	 * without asking.
	 */
	public function test_start_site_creates_a_new_site_when_there_is_no_compose_file(): void
	{
		$command = $this->command_with_exit_code(0);

		$created = $this->in_tmp(fn () => $this->invoke($command, 'start_site', [['sitename' => "it's"]]));

		$this->assertTrue($created);
		$this->assertSame(["camp new 'it'\\''s' --source ."], $command->commands);
	}

	/**
	 * With compose.yaml the site already exists: only `camp up`, and "created"
	 * stays false so an installed site's database is never reset unasked.
	 */
	public function test_start_site_only_starts_an_existing_site(): void
	{
		file_put_contents($this->tmp->path('compose.yaml'), "name: client-site\n");
		$command = $this->command_with_exit_code(0);

		$created = $this->in_tmp(fn () => $this->invoke($command, 'start_site', [['sitename' => 'client-site']]));

		$this->assertFalse($created);
		$this->assertSame(['camp up'], $command->commands);
	}

	public function test_start_site_stops_setup_when_camp_fails(): void
	{
		$command = $this->command_with_exit_code(1);

		$this->expectException(ExitException::class);

		try {
			$this->in_tmp(fn () => $this->invoke($command, 'start_site', [['sitename' => 'acme']]));
		} finally {
			$this->assertStringContainsString("The site didn't start", $this->logger->stderr);
		}
	}

	public function test_generate_auth_file_keeps_an_existing_file(): void
	{
		file_put_contents($this->tmp->path('auth.json'), '{"keep":true}');

		$this->in_tmp(fn () => $this->invoke($this->command, 'generate_auth_file'));

		$this->assertSame('{"keep":true}', file_get_contents($this->tmp->path('auth.json')));
	}

	public function test_project_relative_path_for_camp_commands(): void
	{
		$relative = $this->in_tmp(fn () => $this->invoke($this->command, 'project_relative_path', [$this->tmp->path('setup/data/content/content.xml')]));

		$this->assertSame('setup/data/content/content.xml', $relative);
		$this->assertSame('/elsewhere/file.xml', $this->in_tmp(fn () => $this->invoke($this->command, 'project_relative_path', ['/elsewhere/file.xml'])));
	}

	public function test_validate_theme_package_accepts_composer_names(): void
	{
		$this->assertSame('builtnorth/kitaris-theme', $this->invoke($this->command, 'validate_theme_package', [' BuiltNorth/Kitaris-Theme ']));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function bad_theme_packages(): array
	{
		return [
			'no vendor'      => ['kitaris-theme'],
			'git url'        => ['git@github.com:builtnorth/kitaris-theme.git'],
			'shell chars'    => ['builtnorth/theme; rm -rf /'],
			'with version'   => ['builtnorth/kitaris-theme:^1.0'],
			'path traversal' => ['../theme'],
		];
	}

	/**
	 * @dataProvider bad_theme_packages
	 */
	public function test_validate_theme_package_rejects_anything_else(string $package): void
	{
		$this->expectException(\WP_CLI\ExitException::class);
		$this->invoke($this->command, 'validate_theme_package', [$package]);
	}

	public function test_theme_slug_from_show_path(): void
	{
		$this->assertSame('compass', $this->invoke($this->command, 'theme_slug_from_show_path', ["builtnorth/compass /app/wp-content/themes/compass\n"]));
		$this->assertNull($this->invoke($this->command, 'theme_slug_from_show_path', ["kitaris/seo /app/wp-content/plugins/kitaris-seo\n"]));
	}

	/**
	 * The command with exec() replaced: it records each shell command instead
	 * of running it and answers with the given exit code.
	 */
	private function command_with_exit_code(int $code): SetupBnProjectCommand
	{
		return new class ($code) extends SetupBnProjectCommand {
			/** @var list<string> */
			public array $commands = [];

			public function __construct(private int $code)
			{
			}

			protected function exec($command, $exit_on_error = true)
			{
				$this->commands[] = $command;

				return new ProcessRun(['stdout' => '', 'stderr' => 'camp: failed', 'return_code' => $this->code]);
			}
		};
	}

	/**
	 * Run a callback with the temp dir as the working directory.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	private function in_tmp(callable $callback): mixed
	{
		$previous = getcwd();
		chdir($this->tmp->path());

		try {
			return $callback();
		} finally {
			chdir((string) $previous);
		}
	}
}
