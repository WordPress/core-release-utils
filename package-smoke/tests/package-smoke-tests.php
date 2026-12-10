#!/usr/bin/env php
<?php

declare(strict_types=1);

/** Offline checks for package-smoke.php. No network, no subprocesses. */

require dirname(__DIR__) . '/package-smoke.php';

$failures   = array();
$assertions = 0;

function check(string $label, mixed $expected, mixed $actual): void {
	++$GLOBALS['assertions'];
	if ($expected !== $actual) {
		$GLOBALS['failures'][] = sprintf('%s: expected %s, got %s', $label, var_export($expected, true), var_export($actual, true));
	}
}

function error_of(callable $callback): ?Throwable {
	try {
		$callback();
	} catch (Throwable $error) {
		return $error;
	}
	return null;
}

function check_throws(string $label, callable $callback): void {
	++$GLOBALS['assertions'];
	if (null === error_of($callback)) {
		$GLOBALS['failures'][] = "{$label}: expected an exception";
	}
}

function temporary_path(string $name): string {
	return sys_get_temp_dir() . '/package-smoke-' . $name . '-' . bin2hex(random_bytes(4)) . '.zip';
}

check('6.3 ignores the unload policy error', true, package_smoke_ignores_unload_policy('6.3.14'));
check('4.7 ignores the unload policy error', true, package_smoke_ignores_unload_policy('4.7.39'));
check('6.4 counts the unload policy error', false, package_smoke_ignores_unload_policy('6.4'));
check('6.10 counts the unload policy error', false, package_smoke_ignores_unload_policy('6.10.1'));
check('Previous patch URL', 'https://wordpress.org/wordpress-6.8.2.zip', package_smoke_previous_url('6.8.3'));
check('Patch one uses the initial public release URL', 'https://wordpress.org/wordpress-6.8.zip', package_smoke_previous_url('6.8.1'));
check_throws('Patch zero requires an explicit previous zip', static fn() => package_smoke_previous_url('6.8.0'));
check_throws('Initial release requires an explicit previous zip', static fn() => package_smoke_previous_url('6.8'));
check_throws('Malformed version format is rejected', static fn() => package_smoke_previous_url('6.8.3.1'));

check('Reported version is matched per line despite runtime notices', true, package_smoke_version_reported("\nDeprecated: notice\n\n6.8.3\n", '6.8.3'));
check('Reported version tolerates surrounding whitespace', true, package_smoke_version_reported("  6.8.3  \n", '6.8.3'));
check('Reported version must match a whole line', false, package_smoke_version_reported("6.8.3-src\n", '6.8.3'));
check('Empty version output is not a match', false, package_smoke_version_reported('', '6.8.3'));

check('Older previous release is accepted', null, package_smoke_require_older('6.8.2', '6.8.3'));
check('Initial release counts as patch zero when compared', null, package_smoke_require_older('6.8', '6.8.1'));
check_throws('Same release is not an upgrade', static fn() => package_smoke_require_older('6.8.3', '6.8.3'));
check_throws('Initial release equals its patch-zero spelling', static fn() => package_smoke_require_older('6.8.0', '6.8'));
check_throws('Newer previous release is rejected', static fn() => package_smoke_require_older('6.9', '6.8.3'));

$fresh_steps = package_smoke_package_steps('8890', '6.8.3', null);
check('Fresh install ends by expecting the package version', array('arguments' => array('core', 'version'), 'expects' => '6.8.3', 'blocked' => false, 'retry' => false, 'browser' => false), end($fresh_steps));
check('Fresh install never runs a core update', false, in_array(array('core', 'update', '/var/www/wordpress-package.zip'), array_column($fresh_steps, 'arguments'), true));
check('Only the database connection step retries', array(0), array_keys(array_filter(array_column($fresh_steps, 'retry'))));
check('Core install failures are package failures', false, $fresh_steps[5]['blocked']);
check('Install targets the requested port', '--url=http://localhost:8890', $fresh_steps[5]['arguments'][2]);
$upgrade_steps = package_smoke_package_steps('8890', '6.8.2', '6.8.3');
check('Upgrade verifies the previous version before updating', '6.8.2', $upgrade_steps[6]['expects']);
check('Upgrade updates from the package zip then verifies its version', array(
	array('config', 'set', 'FS_METHOD', 'direct', '--type=constant'),
	array('core', 'update', '/var/www/wordpress-package.zip'),
	array('core', 'update-db'),
	array('core', 'version'),
), array_column(array_slice($upgrade_steps, 7), 'arguments'));
check('Upgrade ends by expecting the package version', '6.8.3', end($upgrade_steps)['expects']);
check('An en_US package never uses the browser installer', array(), array_filter(array_column($upgrade_steps, 'browser')));
$localized_steps = package_smoke_package_steps('8890', '6.8.2', '6.8.3', 'de_DE');
check('A localized package installs through install.php', array('install.php', 'step=2'), $localized_steps[5]['arguments']);
check('Only the install step uses the browser installer', array(5), array_keys(array_filter(array_column($localized_steps, 'browser'))));
check('A localized install failure is a package failure', false, $localized_steps[5]['blocked']);
check('A localized row ends by expecting WPLANG to be the locale', array('arguments' => array('option', 'get', 'WPLANG'), 'expects' => 'de_DE', 'blocked' => false, 'retry' => false, 'browser' => false), end($localized_steps));
check('A localized row still updates from the package zip', true, in_array(array('core', 'update', '/var/www/wordpress-package.zip'), array_column($localized_steps, 'arguments'), true));
check('Localized previous patch URL', 'https://downloads.wordpress.org/release/de_DE/wordpress-6.8.2.zip', package_smoke_previous_url('6.8.3', 'de_DE'));
check('Localized patch one upgrades from the localized initial release', 'https://downloads.wordpress.org/release/ja/wordpress-6.8.zip', package_smoke_previous_url('6.8.1', 'ja'));
check('No --locale means an en_US package', null, package_smoke_locale(array()));
check('--locale is trimmed', 'ckb', package_smoke_locale(array('locale' => ' ckb ')));
check_throws('--locale takes one locale', static fn() => package_smoke_locale(array('locale' => 'de_DE,fr_FR')));
check_throws('--locale refuses en_US', static fn() => package_smoke_locale(array('locale' => 'en_US')));
check_throws('--locale refuses a path', static fn() => package_smoke_locale(array('locale' => '../de_DE')));
check('--locale errors name --locale', '--locale cannot include en_US: it has no localized build.', error_of(static fn() => package_smoke_locale(array('locale' => 'en_US')))?->getMessage());
check('The installer success page passes', array('code' => 0, 'stdout' => '', 'stderr' => '', 'blocked' => false), package_smoke_install_result(200, '<table class="form-table install-success">'));
$install_form = package_smoke_install_result(200, "<h1>Willkommen</h1>\n<p>Bitte gib einen gültigen Benutzernamen an.</p>");
check('The setup form again is a package failure', array(1, false), array($install_form['code'], $install_form['blocked']));
check('The setup form error is quoted', 'The installer did not report success (HTTP 200): Willkommen Bitte gib einen gültigen Benutzernamen an.', $install_form['stderr']);
$install_down = package_smoke_install_result(null, false);
check('No response from the installer is env-blocked', array(1, true, 'The installer did not report success (no HTTP status).'), array($install_down['code'], $install_down['blocked'], $install_down['stderr']));
$install_error = package_smoke_install_result(500, '<p>install-success</p>');
check('A server error is a package failure even with the marker', array(1, false), array($install_error['code'], $install_error['blocked']));

$package_rows = array(
	array('test' => 'WordPress 6.8.3 package: fresh install', 'e2e_smoke' => 'pass', 'status' => 'passed', 'reason' => 'All required checks passed.'),
	array('test' => 'WordPress 6.8.3 package: upgrade from 6.8.2', 'e2e_smoke' => 'fail', 'status' => 'failed', 'reason' => 'Page flow failed.'),
	array('e2e_smoke' => 'pass', 'status' => 'passed', 'reason' => 'All required checks passed.'),
	array('e2e_smoke' => 'env-blocked', 'status' => 'env-blocked'),
);
check('E2E verdicts count once as ran; blocks do not', array(
	'total' => 4, 'ran' => 3, 'percentage' => 75, 'passed' => 2, 'env-blocked' => 1, 'failed' => 1, 'ran_failed' => 1,
), package_smoke_coverage_counts($package_rows));
$package_report = package_smoke_render_report('6.8.3', array_slice($package_rows, 0, 2), 'test run');
check('Package report title', true, str_starts_with($package_report, '# WordPress 6.8.3 package UI smoke'));
check('Package report has only the columns this tool fills', true, str_contains($package_report, "| Test | PHP floor | UI runtime | Site up | E2E smoke |\n"));
check('Package report has no fix-smoke section', false, str_contains($package_report, 'Fix'));
check('Package report lists the failed row', true, str_contains($package_report, '- WordPress 6.8.3 package: upgrade from 6.8.2: Page flow failed.'));

$cleanup_warning = 'Failed to remove temporary worktree /tmp/package-smoke-unremoved: Permission denied.';
$report_clean = package_smoke_render_report('6.8.3', array($package_rows[0]), 'test run', 1);
$report_warned = package_smoke_render_report('6.8.3', array($package_rows[0]), 'test run', 1, array($cleanup_warning));
check('Report without warnings has no cleanup section', false, str_contains($report_clean, 'Cleanup warnings'));
check('Report lists cleanup warnings', true, str_contains($report_warned, "## Cleanup warnings\n\n- {$cleanup_warning}\n"));
check('Cleanup warnings only add their section', $report_clean . "\n## Cleanup warnings\n\n- {$cleanup_warning}\n", $report_warned);

check('Row with a failed check fails', 'failed', package_smoke_status(array('site_up' => 'pass', 'e2e_smoke' => 'fail')));
check('Blocked row without a failure is env-blocked', 'env-blocked', package_smoke_status(array('site_up' => 'env-blocked', 'e2e_smoke' => 'skip')));
check('Site up and walkthrough passed is a pass', 'passed', package_smoke_status(array('site_up' => 'pass', 'e2e_smoke' => 'pass')));

check('Locale list is trimmed and deduplicated', array('it_IT', 'fr_FR'), package_smoke_locales(array('locales' => 'it_IT, fr_FR,it_IT')));
check('No --locales means no locale rows', array(), package_smoke_locales(array()));
check_throws('Empty locale codes are refused', static fn() => package_smoke_locales(array('locales' => 'it_IT,')));
check_throws('en_US is refused', static fn() => package_smoke_locales(array('locales' => 'it_IT,en_US')));

$locale_downloads = array();
$locale_download  = static function (string $url, string $destination) use (&$locale_downloads): void {
	$locale_downloads[] = array($url, $destination);
};
$locale_read = static fn(string $path): array => package_details("<?php\n\$wp_version = '6.8.3';\n\$wp_local_package = 'pt_BR';\n");
$locale_pass = package_smoke_locale_row('pt_BR', '6.8.3', 'locale.zip', $locale_download, $locale_read);
check('Locale version and local package match passes', 'passed', $locale_pass['status']);
check('Locale download uses the exact built URL', array(array('https://downloads.wordpress.org/release/pt_BR/wordpress-6.8.3.zip', 'locale.zip')), $locale_downloads);
$locale_404 = package_smoke_locale_row('pt_BR', '6.8.3', 'locale.zip',
	static function (): void {
		throw new RuntimeException('Unable to copy the package zip after 3 attempt(s): HTTP/1.1 404 Not Found');
	}, $locale_read);
check('Locale download 404 after retries fails', 'failed', $locale_404['status']);
check('Locale download failure retains HTTP status', true, str_contains($locale_404['http'], '404'));
$locale_mismatch = package_smoke_locale_row('pt_BR', '6.8.3', 'locale.zip', $locale_download, static fn(): array => array('version' => '6.8.2', 'local_package' => 'pt_BR'));
check('Locale version mismatch fails', 'failed', $locale_mismatch['status']);
check('Locale version mismatch preserves the version read', '6.8.2', $locale_mismatch['version']);
check('Locale mismatch explains expected and actual versions', 'Version mismatch: expected 6.8.3, read 6.8.2.', $locale_mismatch['reason']);
$locale_english = package_smoke_locale_row('pt_BR', '6.8.3', 'locale.zip', $locale_download,
	static fn(): array => package_details("<?php\n\$wp_version = '6.8.3';\n"));
check('English zip is not a localized build', 'failed', $locale_english['status']);
check('English zip explains missing local package', 'Missing $wp_local_package: not a localized build.', $locale_english['reason']);
$locale_wrong = package_smoke_locale_row('pt_BR', '6.8.3', 'locale.zip', $locale_download,
	static fn(): array => package_details("<?php\n\$wp_version = '6.8.3';\n\$wp_local_package = \"de_DE\";\n"));
check('Wrong local package fails', 'failed', $locale_wrong['status']);
check('Wrong local package preserves the locale read', 'de_DE', $locale_wrong['local_package']);
check('Wrong local package explains expected and actual locales', 'Locale mismatch: expected pt_BR, read de_DE.', $locale_wrong['reason']);

$locale_rows = array_merge(array_slice($package_rows, 0, 2), array($locale_pass, $locale_english, $locale_404, $locale_mismatch));
check('Locale outcomes count alongside English phases', array('total' => 6, 'ran' => 6, 'percentage' => 100, 'passed' => 2, 'env-blocked' => 0, 'failed' => 4, 'ran_failed' => 4), package_smoke_coverage_counts($locale_rows));
$locale_report = package_smoke_render_report('6.8.3', $locale_rows, 'test run');
check('Locale report follows the English phases', true, strpos($locale_report, 'Localized packages') > strpos($locale_report, 'upgrade from 6.8.2'));
check('Locale report includes URL HTTP version and PASS', true, str_contains($locale_report, '| pt_BR | https://downloads.wordpress.org/release/pt_BR/wordpress-6.8.3.zip | HTTP download succeeded | 6.8.3 | pt_BR | PASS |'));
check('Locale report includes missing local package and FAIL', true, str_contains($locale_report, '| HTTP download succeeded | 6.8.3 | missing | FAIL | Missing $wp_local_package: not a localized build.'));

$md5_url = 'https://wordpress.org/wordpress-7.1.4.zip';
$md5_file = temporary_path('md5');
$md5_downloads = array();
$md5_publish = static function (string $content) use (&$md5_downloads): callable {
	return static function (string $url, string $destination) use ($content, &$md5_downloads): void {
		$md5_downloads[] = $url;
		file_put_contents($destination, $content);
	};
};
$md5_match = package_smoke_md5_row('7.1.4', '9761e62677474639e95b6168ed0a650f', $md5_url, $md5_file, $md5_publish("9761E62677474639E95B6168ED0A650F\n"));
check('Matching md5 passes', array('pass', 'passed'), array($md5_match['md5_check'], $md5_match['status']));
check('Published md5 is read from <zip URL>.md5', array('https://wordpress.org/wordpress-7.1.4.zip.md5'), $md5_downloads);
$md5_mismatch = package_smoke_md5_row('7.1.4', '9761e62677474639e95b6168ed0a650f', $md5_url, $md5_file, $md5_publish('00000000000000000000000000000000'));
check('Different md5 fails', array('fail', 'failed'), array($md5_mismatch['md5_check'], $md5_mismatch['status']));
check('Mismatch names both md5s', 'md5 mismatch: tested 9761e62677474639e95b6168ed0a650f, published 00000000000000000000000000000000.', $md5_mismatch['reason']);
$md5_missing = package_smoke_md5_row('7.1.4', '9761e62677474639e95b6168ed0a650f', $md5_url, $md5_file,
	static function (): void {
		throw new RuntimeException('Unable to copy the package zip after 3 attempt(s): HTTP/1.1 404 Not Found');
	});
check('Missing published md5 fails', array('fail', 'failed', 'not read'), array($md5_missing['md5_check'], $md5_missing['status'], $md5_missing['published_md5']));
check('Missing published md5 says why', true, str_starts_with($md5_missing['reason'], 'Unable to fetch the published md5:') && str_contains($md5_missing['reason'], '404'));
$md5_junk = package_smoke_md5_row('7.1.4', '9761e62677474639e95b6168ed0a650f', $md5_url, $md5_file, $md5_publish('Release not found.'));
check('A published md5 that is not an md5 fails', 'failed', $md5_junk['status']);
if (is_file($md5_file)) {
	unlink($md5_file);
}
$md5_local = package_smoke_md5_row('7.1.4', '9761e62677474639e95b6168ed0a650f', null, $md5_file, static fn() => throw new LogicException('No fetch for a local package.'));
check('Local package records its md5 and compares n/a', array('9761e62677474639e95b6168ed0a650f', 'n/a', 'n/a', 'passed'), array($md5_local['md5'], $md5_local['published_md5'], $md5_local['md5_check'], $md5_local['status']));
check('A local package run that passed counts every row as ran', 100, package_smoke_coverage_counts(array($package_rows[0], $md5_local))['percentage']);
$md5_downloads = array();
package_smoke_md5_row('7.1.4', '9761e62677474639e95b6168ed0a650f', $md5_url . '?dl=1#x', $md5_file, $md5_publish('9761e62677474639e95b6168ed0a650f'));
check('The md5 URL drops the query string and fragment', array('https://wordpress.org/wordpress-7.1.4.zip.md5'), $md5_downloads);
$md5_fetched = array();
$md5_secret = package_smoke_md5_row('7.1.4', '9761e62677474639e95b6168ed0a650f', 'https://user:to@ken@mirror.example/wordpress-7.1.4.zip', $md5_file,
	static function (string $url) use (&$md5_fetched): void {
		$md5_fetched[] = $url;
		throw new RuntimeException("copy({$url}): Failed to open stream: HTTP/1.1 404 Not Found");
	});
check('The md5 fetch keeps the credentials', array('https://user:to@ken@mirror.example/wordpress-7.1.4.zip.md5'), $md5_fetched);
check('Credentials stay out of the reported md5 URL', 'https://mirror.example/wordpress-7.1.4.zip.md5', $md5_secret['md5_url']);
check('Credentials stay out of the reason', false, str_contains($md5_secret['reason'], 'ken'));
if (is_file($md5_file)) {
	unlink($md5_file);
}
$md5_rows = array_merge(array_slice($package_rows, 0, 1), array($md5_mismatch));
check('An md5 mismatch counts as a failed test', array('total' => 2, 'ran' => 2, 'percentage' => 100, 'passed' => 1, 'env-blocked' => 0, 'failed' => 1, 'ran_failed' => 1), package_smoke_coverage_counts($md5_rows));
$md5_report = package_smoke_render_report('7.1.4', $md5_rows, 'test run');
check('md5 report row', true, str_contains($md5_report, '| 9761e62677474639e95b6168ed0a650f | https://wordpress.org/wordpress-7.1.4.zip.md5 | 00000000000000000000000000000000 | FAIL | md5 mismatch:'));
check('md5 row stays out of the install table', false, str_contains($md5_report, '| WordPress 7.1.4 package: md5 |'));
check('md5 mismatch is listed as not passed', true, str_contains($md5_report, '- WordPress 7.1.4 package: md5: md5 mismatch:'));

check('Artifact directory drops the .md suffix', '/tmp/report-artifacts/6.8.3-0', package_smoke_artifact_directory('/tmp/report.md', '6.8.3-0'));
check('Unchanged files give no reason', null, package_smoke_source_change_reason(array('wp-includes/version.php' => 'a', 'wp-settings.php' => 'b'), array('wp-includes/version.php' => 'a', 'wp-settings.php' => 'b')));
check('Changed version.php is reported', true, str_contains((string) package_smoke_source_change_reason(array('wp-includes/version.php' => 'a', 'wp-settings.php' => 'b'), array('wp-includes/version.php' => 'c', 'wp-settings.php' => 'b')), 'changed during the run (version.php)'));
check('Duration format', '1h 1m 5s', package_smoke_format_duration(3665));

$late_updater = array('config', 'set', 'AUTOMATIC_UPDATER_DISABLED', 'true', '--raw');
check('Fresh install needs no late automatic update config setting', false, in_array($late_updater, array_column($fresh_steps, 'arguments'), true));
check('Previous install needs no late automatic update config setting', false, in_array($late_updater, array_column($upgrade_steps, 'arguments'), true));

$result = static fn(int $code, string $stderr, string $stdout = ''): array => array('code' => $code, 'stdout' => $stdout, 'stderr' => $stderr);
check('MySQL refusal retries', 'MySQL was not ready for the WordPress install.', package_smoke_install_retry_condition($result(1, "Connection refused\nCan't connect to MySQL server")));
check('Database connection error 2002 retries', 'MySQL was not ready for the WordPress install.', package_smoke_install_retry_condition($result(1, 'Database connection error (2002) Connection refused')));
check('Success never retries', null, package_smoke_install_retry_condition($result(0, 'Connection refused')));
check('Other failures do not retry', null, package_smoke_install_retry_condition($result(1, 'Error: table missing')));
check('Composer advisory start failure is known', 'Composer blocked a pinned development dependency under the current security-advisory policy.', package_smoke_known_start_condition($result(1, 'Packages are affected by security advisories')));
check('Other start failures are not known', null, package_smoke_known_start_condition($result(1, 'docker: daemon not running')));
check('Missing Playwright browser blocks the environment', true, str_starts_with((string) package_smoke_e2e_environment_condition($result(1, "Executable doesn't exist at /x")), "Playwright's browser is not installed"));
check('Browser launch failure blocks the environment', 'The browser process could not start in the local environment.', package_smoke_e2e_environment_condition($result(1, 'Failed to launch the browser process')));
check('A failed walkthrough is not an environment block', null, package_smoke_e2e_environment_condition($result(1, 'SMOKE ERR: timeout')));
check('Command detail keeps error lines and hides paths', '<worktree>/x: error: boom', package_smoke_command_detail("ok\n/tmp/wt/x: error: boom\n", '/tmp/wt', '/tmp/co'));
check('First fatal is trimmed to one line', 'First logged fatal: PHP Fatal error: x', package_smoke_first_fatal_reason(array('new_fatals' => array("PHP Fatal error: x\nstack"))));
check('No fatal gives no reason', '', package_smoke_first_fatal_reason(array()));

$result_dir = sys_get_temp_dir() . '/package-smoke-result-' . bin2hex(random_bytes(4));
mkdir($result_dir);
$flow = array('slug' => '01-home', 'verdict' => 'OK', 'console_errors' => 0);
$functional = static function (array $data) use ($result_dir): array {
	file_put_contents($result_dir . '/result.json', json_encode($data));
	return package_smoke_functional_result($result_dir . '/result.json');
};
check('A clean walkthrough passes', array('ok' => true, 'reason' => 'All functional page flows passed.'), $functional(array('login' => array('logged_in' => true), 'logout' => array('confirmed' => true), 'flows' => array($flow))));
check('Ignored unload policy errors are counted on a pass', array('ok' => true, 'ignored' => 8, 'reason' => 'All functional page flows passed; ignored 8 known unload policy errors.'),
	$functional(array('login' => array('logged_in' => true), 'logout' => array('confirmed' => true), 'flows' => array(array('ignored_console_errors' => 3) + $flow, array('ignored_console_errors' => 5) + $flow))));
check('Zero ignored errors keep the default reason', array('ok' => true, 'reason' => 'All functional page flows passed.'),
	$functional(array('login' => array('logged_in' => true), 'logout' => array('confirmed' => true), 'flows' => array(array('ignored_console_errors' => 0) + $flow))));
check('Failed login, fatal page, and logged fatal are all named', array('ok' => false, 'reason' => 'admin login failed; 01-home returned FATAL; debug.log recorded a new PHP fatal.'),
	$functional(array('login' => array('logged_in' => false), 'logout' => array('confirmed' => true), 'flows' => array(array('verdict' => 'FATAL') + $flow), 'new_fatals' => array('PHP Fatal error: x'))));
check('No flows fails', array('ok' => false, 'reason' => 'no page flows were recorded.'), $functional(array('login' => array('logged_in' => true), 'logout' => array('confirmed' => true), 'flows' => array())));
unlink($result_dir . '/result.json');
check('Missing result.json fails', 'The functional smoke did not write result.json.', package_smoke_functional_result($result_dir . '/result.json')['reason']);
$bad_shapes = $functional(array('login' => array('logged_in' => true), 'logout' => array('confirmed' => true), 'flows' => array(
	array('slug' => 'a', 'verdict' => array('x'), 'console_errors' => 0),
	array('slug' => 'b', 'verdict' => 'OK', 'console_errors' => 1, 'console_error_messages' => 'oops', 'script_failures' => array('bad')),
	array('slug' => 'c', 'verdict' => 'OK', 'console_errors' => 1, 'script_failures' => 'bad'),
	array('slug' => 'd', 'verdict' => 'OK', 'console_errors' => 1, 'script_failures' => array(array('url' => 'u.js', 'status' => 404, 'content_type' => 'text/html'))),
)));
check('Damaged result.json fails each row with a clear reason', array('ok' => false, 'reason' => 'a returned an unknown verdict; b logged console errors; b recorded an invalid script failure; c logged console errors; c recorded an invalid script failure; d logged console errors; d script response: u.js (404 text/html).'), $bad_shapes);
check('An unchecked page fails', false, $functional(array('login' => array('logged_in' => true), 'logout' => array('confirmed' => true), 'flows' => array(array('verdict' => 'UNCHECKED') + $flow)))['ok']);
unlink($result_dir . '/result.json');
rmdir($result_dir);

check('Host npm keeps its own cache without --npm-cache', array('A' => '1'), package_smoke_host_npm_environment(array('A' => '1'), array('path' => '/tmp/x', 'temporary' => true)));
check('Host npm uses --npm-cache', array('A' => '1', 'npm_config_cache' => '/cache'), package_smoke_host_npm_environment(array('A' => '1'), array('path' => '/cache', 'temporary' => false)));

check('Container npm runs as the user with the cache mounted', array(
	'docker', 'run', '--rm', '--platform=linux/amd64', '--user=501:20', '--volume=/wt:/workspace', '--volume=/cache:/tmp/.npm', '--workdir=/workspace',
	'--env', 'HOME=/tmp', '--env', 'PUPPETEER_SKIP_CHROMIUM_DOWNLOAD=true', '--env', 'PUPPETEER_SKIP_DOWNLOAD=true', '--env', 'LOCAL_PORT=8889',
	'node:14-bullseye', 'npm', 'ci',
), package_smoke_container_npm_command('/wt', '/cache', array('LOCAL_PORT' => '8889'), array('ci'), 'node:14-bullseye', 'linux/amd64', 501, 20));
check('Lockfile search finds a nested package', true, package_smoke_lockfile_has_package(array('dependencies' => array('a' => array('dependencies' => array('node-sass' => array('version' => '4.0.0'))))), 'node-sass'));
check('Lockfile search needs a version', false, package_smoke_lockfile_has_package(array('node-sass' => array()), 'node-sass'));
check('PHP target uses the release-line matrix', array('floor' => '7.4', 'versions' => array('7.4', '8.4')), package_smoke_php_target(array('7.1' => array('7.4', '8.4')), array('7.1' => '7.4'), '7.1'));
check_throws('PHP target needs a matrix entry', static fn() => package_smoke_php_target(array(), array(), '7.1'));
check_throws('Commands need env:cli', static fn() => package_smoke_commands(array('env:start' => 'x', 'env:clean' => 'x')));
check('Commands prefer env:clean', 'env:clean', package_smoke_commands(array('env:start' => 'x', 'env:cli' => 'x', 'env:clean' => 'x', 'env:stop' => 'x'))['clean']);
check('Commands need no build or env:install script', array('start' => 'env:start', 'cli' => 'env:cli', 'clean' => 'env:stop'), package_smoke_commands(array('env:start' => 'x', 'env:cli' => 'x', 'env:stop' => 'x')));
check('Release line from a patch version', '7.1', release_line('7.1.4'));

foreach ($failures as $failure) {
	echo "FAIL {$failure}\n";
}
echo ($failures ? 'FAILED' : 'OK') . ": {$assertions} assertions, " . count($failures) . " failures\n";
exit($failures ? 1 : 0);
