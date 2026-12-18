#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/lib.php';

/**
 * Generate or verify WordPress release tag commands without executing them.
 * Usage: php svn-tags.php --generate --branches=6.5,6.4,6.3
 * Usage: php svn-tags.php --verify [--branches=6.5,6.4] [--file=commands.txt]
 * Usage: php svn-tags.php --audit [--branches=6.5,6.4] [--file=commands.txt]
 * Usage: php svn-tags.php --audit --tags=6.5.12,6.4.9 (checks each landed message's form instead of a command)
 * Usage: php svn-tags.php --post-bump --branches=7.1 > post-bump.diff (prints the version bump that follows a release)
 * Ranges: --branch-start=6.5 --branch-end=6.3 replaces --branches with 6.5,6.4,6.3.
 * Options: --svn=URL (repository root), --min-age=60s (whole number with s, m, or h).
 * Exit 0: all checks pass. Exit 2: findings. Exit 1: malformed input or tool failure.
 * Needs PHP 8.1 and svn. Tests: php tests/svn-tags-tests.php
 */

const DEFAULT_SVN = 'https://develop.svn.wordpress.org';
const ROW         = "%-8s %-26s %-16s %-8s %-13s %-12s %s\n";
const AUDIT_ROW   = "%-8s %-16s %-10s %-16s %-10s %-26s %-10s %s\n";
const USAGE       = 'Usage: svn-tags.php (--generate BRANCHES | --verify [BRANCHES] [--file=path] | --audit [BRANCHES] [--file=path | --tags=X.Y.Z,...] | --post-bump --branches=X.Y) [--svn=URL] [--min-age=60s (generate/verify only)]' . "\n" . 'BRANCHES: --branches=X.Y,... or --branch-start=X.Y --branch-end=X.Y';

function parse_duration(string $text): int {
	if (1 !== preg_match('/^(\d{1,9})([smh]?)$/', $text, $match)) {
		throw new InvalidArgumentException("Bad duration: '{$text}'. Use a whole number with s (default), m, or h.");
	}
	return (int) $match[1] * array('' => 1, 's' => 1, 'm' => 60, 'h' => 3600)[$match[2]];
}

function parse_branches(string $text): array {
	$branches = array_values(array_unique(preg_split('/[\s,]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY)));
	if (!$branches) {
		throw new InvalidArgumentException('--branches is empty.');
	}
	foreach ($branches as $branch) {
		if (1 !== preg_match('/^\d+\.\d+$/D', $branch)) {
			throw new InvalidArgumentException("Bad branch: '{$branch}'. Expected X.Y.");
		}
	}
	return $branches;
}

/** WordPress branches roll over after X.9, so 4.8 to 5.1 is 4.8,4.9,5.0,5.1. Order follows start to end. */
function branch_range(string $start, string $end): array {
	$bounds = array();
	foreach (array('--branch-start' => $start, '--branch-end' => $end) as $name => $branch) {
		if (1 !== preg_match('/^(\d+)\.(\d)$/D', $branch, $match)) {
			throw new InvalidArgumentException("Bad {$name}: '{$branch}'. Expected X.Y with a single-digit Y.");
		}
		$bounds[] = (int) $match[1] * 10 + (int) $match[2];
	}
	$branches = array();
	foreach (range($bounds[0], $bounds[1]) as $index) {
		$branches[] = intdiv($index, 10) . '.' . $index % 10;
	}
	return $branches;
}

function parse_svn_url(string $url): string {
	$url = rtrim($url, '/');
	if (1 !== preg_match('#^https?://[A-Za-z0-9.-]+(?::[0-9]+)?(?:/[A-Za-z0-9._~-]+)*$#D', $url)) {
		throw new InvalidArgumentException('--svn must be an http(s) repository URL without credentials, query, or shell characters.');
	}
	return $url;
}

/** Read a literal assignment without executing PHP or matching assignments inside comments. */
function parse_wp_version(string $body): string {
	$tokens = array_values(array_filter(token_get_all($body), static fn($token): bool => !is_array($token) || !in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)));
	$version = null;
	foreach ($tokens as $index => $token) {
		if (!is_array($token) || T_VARIABLE !== $token[0] || '$wp_version' !== $token[1] || '=' !== ($tokens[$index + 1] ?? null)) {
			continue;
		}
		if (null !== $version) {
			throw new RuntimeException('Multiple wp_version assignments in version.php.');
		}
		$value = $tokens[$index + 2] ?? null;
		if (!is_array($value) || T_CONSTANT_ENCAPSED_STRING !== $value[0] || ';' !== ($tokens[$index + 3] ?? null)) {
			throw new RuntimeException('wp_version is not a literal string assignment.');
		}
		$version = substr($value[1], 1, -1);
	}
	if (null === $version) {
		throw new RuntimeException('No wp_version assignment in version.php.');
	}
	return $version;
}

function release_tag(string $version): ?string {
	$tag = str_ends_with($version, '-src') ? substr($version, 0, -4) : $version;
	return 1 === preg_match('/^\d+\.\d+(?:\.\d+)?$/D', $tag) ? $tag : null;
}

function parse_command(string $line, string $svn_url = DEFAULT_SVN): array {
	if (1 !== preg_match('/^svn[ \t]+cp[ \t]+(\S+)[ \t]+(\S+)[ \t]+-m[ \t]+([\'"])([^\r\n]*?)\3[ \t]*$/D', trim($line, " \t"), $match)) {
		throw new InvalidArgumentException('Expected svn cp <branch> <tag> -m "<message>".');
	}
	$base = '(?:' . preg_quote($svn_url, '#') . '|\^)';
	if (1 !== preg_match('#^' . $base . '/branches/(\d+\.\d+)/?$#D', $match[1], $from)
		|| 1 !== preg_match('#^' . $base . '/tags/(\d+\.\d+(?:\.\d+)?)/?$#D', $match[2], $to)) {
		throw new InvalidArgumentException('Source must be a branch and destination a release tag in the configured SVN repository.');
	}
	return array('branch' => $from[1], 'tag' => $to[1], 'message' => $match[4]);
}

function message_form(string $message, string $tag): ?string {
	if (1 === preg_match('/^(Tag|Tagging WordPress) ' . preg_quote($tag, '/') . '\.?$/D', $message, $match)) {
		return $match[1];
	}
	return null;
}

function parse_log(string $output): array {
	$log = simplexml_load_string($output, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
	if (false === $log || 'log' !== $log->getName() || 1 !== count($log->logentry)
		|| 1 !== preg_match('/^\d+$/D', (string) $log->logentry['revision']) || 1 !== count($log->logentry->date)) {
		throw new RuntimeException('svn log returned no revision and timestamp.');
	}
	$timestamp = (string) $log->logentry->date;
	if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $timestamp)) {
		throw new RuntimeException('svn log returned an invalid timestamp.');
	}
	$date   = DateTimeImmutable::createFromFormat(str_contains($timestamp, '.') ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP', $timestamp);
	$errors = DateTimeImmutable::getLastErrors();
	if (false === $date || (false !== $errors && ($errors['warning_count'] || $errors['error_count']))) {
		throw new RuntimeException('svn log returned an invalid timestamp.');
	}
	return array('revision' => (string) $log->logentry['revision'], 'time' => $date->getTimestamp());
}

/** Only path-not-found diagnostics mean an absent tag; authentication and transport errors must fail. */
function missing_path(string $stderr): bool {
	preg_match_all('/^svn: (?:warning: )?[EW](\d{6}):[^\r\n]*/m', $stderr, $codes);
	return (bool) $codes[1]
		&& !array_diff($codes[1], array('160013', '170000', '200009'))
		&& 1 === preg_match('/^svn: (?:warning: )?(?:W170000:[^\r\n]*non-existent|[EW]160013:[^\r\n]*(?:not found|does not exist))/m', $stderr);
}

/** @return array{code:int,stdout:string,stderr:string} */
function run_svn(array $args): array {
	if (!in_array($args[0] ?? '', array('cat', 'info', 'log'), true)) {
		throw new InvalidArgumentException('Only SVN reads are supported.');
	}
	if (!function_exists('proc_open')) {
		throw new RuntimeException('proc_open is required to read SVN.');
	}
	$environment           = getenv();
	$environment['LC_ALL'] = 'C';
	$process = proc_open(array_merge(array('svn', '--non-interactive', '--no-auth-cache'), $args), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $environment);
	if (!is_resource($process)) {
		throw new RuntimeException('Unable to start svn.');
	}
	fclose($pipes[0]);
	$output = array(1 => '', 2 => '');
	$open   = array(1 => $pipes[1], 2 => $pipes[2]);
	foreach ($open as $pipe) {
		stream_set_blocking($pipe, false);
	}
	while ($open) {
		$read = array_values($open);
		$write = $except = null;
		if (false === stream_select($read, $write, $except, null)) {
			foreach ($open as $pipe) {
				fclose($pipe);
			}
			proc_terminate($process);
			proc_close($process);
			throw new RuntimeException('Unable to read svn output.');
		}
		foreach ($open as $key => $pipe) {
			if (in_array($pipe, $read, true)) {
				$output[$key] .= stream_get_contents($pipe);
				if (feof($pipe)) {
					fclose($pipe);
					unset($open[$key]);
				}
			}
		}
	}
	return array('code' => proc_close($process), 'stdout' => $output[1], 'stderr' => $output[2]);
}

/** The reader receives SVN arguments and returns code, stdout, and stderr. */
function svn_read(array $args, ?callable $svn = null, bool $allow_missing = false): ?string {
	$result = ($svn ?? 'run_svn')($args);
	if (0 === $result['code']) {
		return $result['stdout'];
	}
	if ($allow_missing && missing_path($result['stderr'])) {
		return null;
	}
	throw new RuntimeException('svn ' . implode(' ', $args) . ' failed: ' . trim($result['stderr']));
}

function command_line(string $svn_url, string $branch, string $tag, ?string $message = null): string {
	$message ??= "Tag {$tag}";
	return "svn cp {$svn_url}/branches/{$branch} {$svn_url}/tags/{$tag} -m \"{$message}\"";
}

/** Collect all rows and findings before releasing any commands to stdout. */
function check_tags(array $entries, bool $generate, ?array $expected, string $svn_url, int $min_age, ?callable $svn = null, ?int $now = null): array {
	$rows = $findings = $forms = $message_forms = $branches = $tags = $commands = array();
	$tool_error = false;
	foreach ($entries as $entry) {
		$branch = $entry['branch'];
		$tag    = $entry['tag'] ?? null;
		$label  = isset($entry['line']) ? "Line {$entry['line']} ({$branch})" : "Branch {$branch}";
		$issues = array();
		$row    = array($branch, '-', $tag ?? '-', '-', '-', '-', 'PASS');
		if (isset($branches[$branch])) {
			$issues[] = "{$label}: duplicate branch {$branch}.";
		}
		$branches[$branch] = true;
		try {
			$version = parse_wp_version(svn_read(array('cat', "{$svn_url}/branches/{$branch}/src/wp-includes/version.php"), $svn));
			$row[1]  = $version;
			$head    = release_tag($version);
			if (null === $head) {
				$issues[] = "{$label}: unbumped version '{$version}'.";
			} elseif ($head !== $branch && !str_starts_with($head, $branch . '.')) {
				$issues[] = "{$label}: version '{$version}' does not belong to branch {$branch}.";
			}
			if ($generate) {
				$tag = $head;
			} elseif (null !== $head && $tag !== $head) {
				$issues[] = "{$label}: tag {$tag} differs from branch version '{$version}' (expected {$head}).";
			}
			$row[2] = $tag ?? '-';
			if (null !== $tag) {
				$row[3] = null === svn_read(array('info', "{$svn_url}/tags/{$tag}"), $svn, true) ? 'no' : 'yes';
				if ('yes' === $row[3]) {
					$issues[] = "{$label}: tag {$tag} already exists.";
				}
			}
			$log    = parse_log(svn_read(array('log', '--xml', '-q', '-l', '1', "{$svn_url}/branches/{$branch}"), $svn));
			$age    = ($now ?? time()) - $log['time'];
			$row[4] = 'r' . $log['revision'];
			$row[5] = "{$age}s";
			if ($age < $min_age) {
				$issues[] = "{$label}: {$row[4]} is {$age}s old; requires at least {$min_age}s.";
			}
		} catch (Throwable $error) {
			$tool_error = true;
			$row[6]     = 'ERROR';
			$issues[]   = "{$label}: {$error->getMessage()}";
		}
		if (null !== $tag) {
			if (isset($tags[$tag])) {
				$issues[] = "{$label}: duplicate tag {$tag}.";
			}
			$tags[$tag] = true;
			$commands[] = command_line($svn_url, $branch, $tag, $generate ? null : $entry['message']);
		}
		if (!$generate) {
			$form = message_form($entry['message'], $tag);
			$forms[] = "{$label}: message form " . ($form ?? 'unrecognized') . '.';
			if (null === $form) {
				$issues[] = "{$label}: message must name tag {$tag} as 'Tag {$tag}' or 'Tagging WordPress {$tag}.'";
			} else {
				$message_forms[$form] = true;
			}
		}
		if ($issues && 'ERROR' !== $row[6]) {
			$row[6] = 'FAIL';
		}
		$rows[] = $row;
		$findings = array_merge($findings, $issues);
	}
	if (count($message_forms) > 1) {
		$findings[] = 'List mixes message forms: Tag and Tagging WordPress.';
	}
	if (null !== $expected) {
		$missing = array_diff($expected, array_keys($branches));
		$extra   = array_diff(array_keys($branches), $expected);
		if ($missing) {
			$findings[] = 'Missing branches: ' . implode(', ', $missing) . '.';
		}
		if ($extra) {
			$findings[] = 'Extra branches: ' . implode(', ', $extra) . '.';
		}
	}
	$stderr = sprintf(ROW, 'Branch', 'Version read', 'Tag', 'Exists?', 'Last revision', 'Age', 'Verdict');
	foreach ($rows as $row) {
		$stderr .= sprintf(ROW, ...$row);
	}
	foreach (array_merge($forms, $findings) as $detail) {
		$stderr .= $detail . "\n";
	}
	$code = $tool_error ? 1 : ($findings ? 2 : 0);
	$stderr .= 0 === $code ? 'PASS: ' . count($rows) . " branches checked.\n" : "FAIL: see findings above.\n";
	return array('code' => $code, 'stdout' => 0 === $code ? implode("\n", $commands) . "\n" : '', 'stderr' => $stderr);
}

function audit_post_bump(string $branch, string $tag, string $copy, string $label, string $svn_url, ?callable $svn = null): array {
	$start  = (int) $copy + 1;
	$output = svn_read(array('log', '--xml', '-v', '-r', "{$start}:HEAD", '-l', '1', "{$svn_url}/branches/{$branch}"), $svn);
	$log    = simplexml_load_string($output, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
	if (false === $log || 'log' !== $log->getName() || count($log->logentry) > 1) {
		throw new RuntimeException('svn log returned invalid post-release branch history.');
	}
	if (0 === count($log->logentry)) {
		return array('none', array());
	}
	$revision = (string) $log->logentry['revision'];
	if (1 !== preg_match('/^\d+$/D', $revision) || (int) $revision < $start) {
		throw new RuntimeException('svn log returned an invalid post-release revision.');
	}
	$paths = array();
	foreach ($log->logentry->xpath('paths/path') as $path) {
		$paths[(string) $path] = (string) $path['action'];
	}
	$base = "/branches/{$branch}/";
	if (!isset($paths[$base . 'src/wp-includes/version.php'])) {
		return array('none', array());
	}
	$issues = array();
	$files  = array('src/wp-includes/version.php', 'composer.json', 'package.json', 'package-lock.json');
	foreach ($paths as $path => $action) {
		if (!in_array($path, array_map(static fn($file): string => $base . $file, $files), true)) {
			$issues[] = "{$label}: post-release bump r{$revision} changed unexpected path {$path}.";
		}
		if ('M' !== $action) {
			$issues[] = "{$label}: post-release bump r{$revision} action '{$action}' for {$path} is not M.";
		}
	}
	$parts    = explode('.', $tag);
	$next     = $parts[0] . '.' . $parts[1] . '.' . ((int) ($parts[2] ?? 0) + 1);
	$expected = "{$next}-alpha-{$revision}-src";
	$previous = (int) $revision - 1;
	$before   = svn_read(array('cat', "{$svn_url}{$base}src/wp-includes/version.php@{$previous}"), $svn);
	$after    = svn_read(array('cat', "{$svn_url}{$base}src/wp-includes/version.php@{$revision}"), $svn, true);
	try {
		$version = parse_wp_version($after ?? '');
		if ($expected !== $version) {
			$issues[] = "{$label}: post-release bump r{$revision} version '{$version}' is not '{$expected}'.";
		}
		if ($tag . '-src' !== parse_wp_version($before)) {
			$issues[] = "{$label}: version.php before post-release bump r{$revision} does not read '{$tag}-src'.";
		}
		$tokens = token_get_all($before);
		$keys   = array_keys(array_filter($tokens, static fn($token): bool => !is_array($token) || !in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)));
		foreach ($keys as $index => $key) {
			if (is_array($tokens[$key]) && T_VARIABLE === $tokens[$key][0] && '$wp_version' === $tokens[$key][1] && '=' === ($tokens[$keys[$index + 1] ?? -1] ?? null)) {
				$literal = $keys[$index + 2];
				$quote   = $tokens[$literal][1][0];
				$tokens[$literal][1] = $quote . $expected . $quote;
			}
		}
		if ($after !== implode('', array_map(static fn($token): string => is_array($token) ? $token[1] : $token, $tokens))) {
			$issues[] = "{$label}: post-release bump r{$revision} changed version.php beyond the wp_version literal.";
		}
	} catch (RuntimeException $error) {
		$issues[] = "{$label}: post-release bump r{$revision}: {$error->getMessage()}";
	}
	foreach (array_slice($files, 1) as $file) {
		$before  = svn_read(array('cat', "{$svn_url}{$base}{$file}@{$previous}"), $svn, true);
		$touched = isset($paths[$base . $file]);
		if (!$touched) {
			if (null !== $before) {
				$issues[] = "{$label}: post-release bump r{$revision} did not change {$file}.";
			}
			continue;
		}
		$after = svn_read(array('cat', "{$svn_url}{$base}{$file}@{$revision}"), $svn, true);
		try {
			$old = json_decode($before ?? '', false, 512, JSON_THROW_ON_ERROR);
			$new = json_decode($after ?? '', false, 512, JSON_THROW_ON_ERROR);
			if (!$old instanceof stdClass || !$new instanceof stdClass) {
				$issues[] = "{$label}: post-release bump r{$revision} has invalid JSON data in {$file}.";
				continue;
			}
			$lock_root = 'package-lock.json' === $file ? ($old->packages->{''} ?? null) : null;
			if ($tag !== ($old->version ?? null) || ('package-lock.json' === $file && (!$lock_root instanceof stdClass || $tag !== ($lock_root->version ?? null)))) {
				$issues[] = "{$label}: {$file} version fields before post-release bump r{$revision} do not read '{$tag}'.";
				continue;
			}
			$old->version = $next;
			if ($lock_root instanceof stdClass) {
				$lock_root->version = $next;
			}
			// Objects and lists stay distinct; key order does not matter.
			$canonical = static function (mixed $value) use (&$canonical): mixed {
				if ($value instanceof stdClass) {
					$data = get_object_vars($value);
					ksort($data, SORT_STRING);
					return array('object' => array_map($canonical, $data));
				}
				return is_array($value) ? array('list' => array_map($canonical, $value)) : $value;
			};
			if ($canonical($old) !== $canonical($new)) {
				$issues[] = "{$label}: post-release bump r{$revision} changed {$file} beyond the required version fields or left them incorrect.";
			}
		} catch (JsonException $error) {
			$issues[] = "{$label}: post-release bump r{$revision} has invalid JSON in {$file}: {$error->getMessage()}";
		}
	}
	return array('r' . $revision, $issues);
}

function audit_tags(array $entries, ?array $expected, string $svn_url, ?callable $svn = null): array {
	$rows = $findings = $forms = $message_forms = $branches = $tags = array();
	$tool_error = false;
	foreach ($entries as $entry) {
		$branch = $entry['branch'];
		$tag    = $entry['tag'];
		$label  = isset($entry['line']) ? "Line {$entry['line']} ({$branch})" : "Tag {$tag} ({$branch})";
		$issues = array();
		$row    = array($branch, $tag, '-', '-', '-', '-', '-', 'PASS');
		$landed = null;
		if (isset($branches[$branch])) {
			$issues[] = "{$label}: duplicate branch {$branch}.";
		}
		$branches[$branch] = true;
		if (isset($tags[$tag])) {
			$issues[] = "{$label}: duplicate tag {$tag}.";
		}
		$tags[$tag] = true;
		try {
			$output = svn_read(array('log', '--xml', '-v', '--stop-on-copy', "{$svn_url}/tags/{$tag}"), $svn, true);
			if (null === $output) {
				$issues[] = "{$label}: tag {$tag} does not exist.";
			} else {
				$log = simplexml_load_string($output, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
				if (false === $log || 'log' !== $log->getName() || 0 === count($log->logentry)) {
					throw new RuntimeException('svn log returned no tag creation history.');
				}
				$revs = array();
				foreach ($log->logentry as $item) {
					if (1 !== preg_match('/^\d+$/D', (string) $item['revision'])) {
						throw new RuntimeException('svn log returned an invalid revision.');
					}
					$revs[] = 'r' . $item['revision'];
				}
				$row[2] = array_pop($revs);
				if ($revs) {
					$issues[] = "{$label}: tag {$tag} changed after creation in " . implode(', ', $revs) . '.';
				}
				$created = $log->logentry[count($log->logentry) - 1];
				$paths   = $created->xpath('paths/path');
				if (1 !== count($paths)) {
					$issues[] = "{$label}: tag {$tag} creation revision has " . count($paths) . ' paths; expected exactly one.';
				}
				$path   = $paths[0] ?? null;
				$action = (string) ($path['action'] ?? '');
				$source = (string) ($path['copyfrom-path'] ?? '');
				$copy   = (string) ($path['copyfrom-rev'] ?? '');
				if ('A' !== $action) {
					$issues[] = "{$label}: tag {$tag} creation action '{$action}' is not A.";
				}
				if ("/tags/{$tag}" !== (string) $path) {
					$issues[] = "{$label}: tag {$tag} creation path '{$path}' is not /tags/{$tag}.";
				}
				if ("/branches/{$branch}" !== $source) {
					$issues[] = "{$label}: tag {$tag} source branch '{$source}' is not /branches/{$branch}.";
				}
				if ('' === $source || 1 !== preg_match('/^\d+$/D', $copy)) {
					$issues[] = "{$label}: tag {$tag} has no copy source with a numeric revision.";
				} else {
					$row[3] = (str_starts_with($source, '/branches/') ? substr($source, 10) : $source) . '@' . $copy;
				}
				$message = rtrim((string) $created->msg);
				$landed  = $message;
				if (null !== $entry['message'] && $entry['message'] !== $message) {
					$issues[] = "{$label}: tag {$tag} landed message '{$message}' differs from command message '{$entry['message']}'.";
				}
				$version = parse_wp_version(svn_read(array('cat', "{$svn_url}/tags/{$tag}/src/wp-includes/version.php@" . substr($row[2], 1)), $svn));
				$row[5]  = $version;
				if ($tag !== release_tag($version)) {
					$issues[] = "{$label}: tag {$tag} differs from tag version '{$version}'.";
				}
				if ("/branches/{$branch}" === $source && 1 === preg_match('/^\d+$/D', $copy)) {
					$last = parse_log(svn_read(array('log', '--xml', '-q', '-l', '1', "{$svn_url}/branches/{$branch}@{$copy}"), $svn));
					$bump = parse_log(svn_read(array('log', '--xml', '-q', '-l', '1', "{$svn_url}/branches/{$branch}/src/wp-includes/version.php@{$copy}"), $svn));
					$row[4] = 'r' . $bump['revision'];
					if ($last['revision'] !== $bump['revision']) {
						$issues[] = "{$label}: branches/{$branch} changed in r{$last['revision']} after the version bump r{$bump['revision']}, before the tag copy.";
					}
				}
				if (1 === preg_match('/^\d+$/D', $copy)) {
					[$row[6], $post_issues] = audit_post_bump($branch, $tag, $copy, $label, $svn_url, $svn);
					$issues = array_merge($issues, $post_issues);
				}
			}
		} catch (Throwable $error) {
			$tool_error = true;
			$row[7]     = 'ERROR';
			$issues[]   = "{$label}: {$error->getMessage()}";
		}
		$form_message = $entry['message'] ?? $landed;
		if (null !== $form_message) {
			$form = message_form($form_message, $tag);
			$forms[] = "{$label}: message form " . ($form ?? 'unrecognized') . '.';
			if (null === $form) {
				$issues[] = "{$label}: message must name tag {$tag} as 'Tag {$tag}' or 'Tagging WordPress {$tag}.'";
			} else {
				$message_forms[$form] = true;
			}
		}
		if ($issues && 'ERROR' !== $row[7]) {
			$row[7] = 'FAIL';
		}
		$rows[] = $row;
		$findings = array_merge($findings, $issues);
	}
	if (count($message_forms) > 1) {
		$findings[] = 'List mixes message forms: Tag and Tagging WordPress.';
	}
	if (null !== $expected) {
		$missing = array_diff($expected, array_keys($branches));
		$extra   = array_diff(array_keys($branches), $expected);
		if ($missing) {
			$findings[] = 'Missing branches: ' . implode(', ', $missing) . '.';
		}
		if ($extra) {
			$findings[] = 'Extra branches: ' . implode(', ', $extra) . '.';
		}
	}
	$stderr = sprintf(AUDIT_ROW, 'Branch', 'Tag', 'Created', 'Copied from', 'Bump', 'Version read', 'Post bump', 'Verdict');
	foreach ($rows as $row) {
		$stderr .= sprintf(AUDIT_ROW, ...$row);
	}
	foreach (array_merge($forms, $findings) as $detail) {
		$stderr .= $detail . "\n";
	}
	$code = $tool_error ? 1 : ($findings ? 2 : 0);
	$stderr .= 0 === $code ? 'PASS: ' . count($rows) . " tags audited.\n" : "FAIL: see findings above.\n";
	return array('code' => $code, 'stdout' => '', 'stderr' => $stderr);
}

/** Unified diff of two texts with the same number of lines. */
function line_diff(string $path, string $before, string $after, string $revision): string {
	$old     = explode("\n", $before);
	$new     = explode("\n", $after);
	$last    = count($old) - 1;
	$changed = array_keys(array_diff_assoc($old, $new));
	if (!$changed || count($old) !== count($new)) {
		throw new RuntimeException("Cannot make a patch for {$path}.");
	}
	// svn patch also ends a line at a lone CR, so it would read other lines than this patch shows.
	if (str_contains($before, "\r")) {
		throw new RuntimeException("{$path} contains a carriage return. Cannot make a patch for it.");
	}
	$hunks = array();
	foreach ($changed as $line) {
		$end = min($last, $line + 3);
		if ($hunks && $line - 3 <= $hunks[count($hunks) - 1][1] + 1) {
			$hunks[count($hunks) - 1][1] = $end;
		} else {
			$hunks[] = array(max(0, $line - 3), $end);
		}
	}
	$diff = "Index: {$path}\n" . str_repeat('=', 67) . "\n--- {$path}\t(revision {$revision})\n+++ {$path}\t(working copy)\n";
	foreach ($hunks as [$start, $end]) {
		// A final newline leaves an empty last element, which is not a line of the file.
		if ($end === $last && '' === $old[$last]) {
			--$end;
		}
		$range = ($start + 1) . ',' . ($end - $start + 1);
		$diff .= "@@ -{$range} +{$range} @@\n";
		for ($line = $start; $line <= $end; ++$line) {
			$eol   = $line === $last ? "\n\\ No newline at end of file\n" : "\n";
			$diff .= $old[$line] === $new[$line] ? " {$old[$line]}{$eol}" : "-{$old[$line]}{$eol}+{$new[$line]}{$eol}";
		}
	}
	return $diff;
}

/** Edit the text, not the decoded data, so that spacing stays as it is. */
function bump_json(string $file, string $body, string $tag, string $next): ?string {
	$data   = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
	$fields = array($data);
	if ('package-lock.json' === $file) {
		$fields[] = $data->packages->{''} ?? null;
	}
	foreach ($fields as $field) {
		if ($tag !== ($field->version ?? null)) {
			return null;
		}
		$field->version = $next;
	}
	$after = preg_replace('/("version"\s*:\s*")' . preg_quote($tag, '/') . '"/', '${1}' . $next . '"', $body, count($fields));
	// A dependency can have the same version, so make sure that the right fields changed.
	if (json_encode($data, JSON_THROW_ON_ERROR) !== json_encode(json_decode($after, false, 512, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR)) {
		throw new RuntimeException("Cannot find the version fields in the text of {$file}.");
	}
	return $after;
}

/** The version contains the number of the bump commit itself, so the patch is good for one revision only. */
function post_bump(string $branch, string $svn_url, ?callable $svn = null): array {
	$refuse = static fn(array $findings): array => array('code' => 2, 'stdout' => '', 'stderr' => implode("\n", $findings) . "\nFAIL: see findings above.\n");
	$head   = trim(svn_read(array('info', '--show-item', 'revision', $svn_url), $svn));
	if (1 !== preg_match('/^\d+$/D', $head)) {
		throw new RuntimeException('svn info returned no revision.');
	}
	$revision     = (int) $head + 1;
	$base         = "{$svn_url}/branches/{$branch}";
	$version_file = 'src/wp-includes/version.php';
	$body         = svn_read(array('cat', "{$base}/{$version_file}@{$head}"), $svn);
	$version      = parse_wp_version($body);
	if ("{$branch}-src" === $version) {
		return $refuse(array("Branch {$branch}: version '{$version}' is a major release. This mode does not support the first bump after a major release."));
	}
	if (1 !== preg_match('/^' . preg_quote($branch, '/') . '\.([1-9]\d*)-src$/D', $version, $match)) {
		return $refuse(array("Branch {$branch}: version '{$version}' is not '{$branch}.Z-src'. The post-release bump landed already, or the release bump did not."));
	}
	$tag      = substr($version, 0, -4);
	$next     = $branch . '.' . ((int) $match[1] + 1);
	$bumped   = "{$next}-alpha-{$revision}-src";
	$findings = array();
	$warning  = '';

	$history = svn_read(array('log', '--xml', '-v', '--stop-on-copy', "{$svn_url}/tags/{$tag}"), $svn, true);
	if (null === $history) {
		$findings[] = "Branch {$branch}: tag {$tag} does not exist. Create the tag before the post-release bump.";
	} else {
		$log  = simplexml_load_string($history, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		$copy = false === $log ? '' : (string) ($log->xpath('logentry[last()]/paths/path/@copyfrom-rev')[0] ?? '');
		if (1 !== preg_match('/^\d+$/D', $copy)) {
			throw new RuntimeException("Tag {$tag} has no copy source with a numeric revision.");
		}
		$start = (int) $copy + 1;
		$log   = simplexml_load_string(svn_read(array('log', '--xml', '-q', '-r', "{$start}:{$head}", '-l', '1', $base), $svn), SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		if (false === $log || 'log' !== $log->getName()) {
			throw new RuntimeException('svn log returned invalid branch history.');
		}
		if (count($log->logentry)) {
			$warning = "WARNING: branch {$branch} changed in r{$log->logentry['revision']}, after tag {$tag} was made. The audit looks only at that change, so it cannot check this bump.\n";
		}
	}

	$after = preg_replace('/(\$wp_version\s*=\s*([\'"]))' . preg_quote($version, '/') . '\2/', '${1}' . $bumped . '${2}', $body, -1, $count);
	if (1 !== $count || $bumped !== parse_wp_version($after)) {
		throw new RuntimeException("Cannot find one wp_version assignment in the text of {$version_file}.");
	}
	$files = array($version_file);
	$patch = line_diff($version_file, $body, $after, $head);
	foreach (array('composer.json', 'package.json', 'package-lock.json') as $file) {
		$body = svn_read(array('cat', "{$base}/{$file}@{$head}"), $svn, true);
		if (null === $body) {
			continue;
		}
		try {
			$after = bump_json($file, $body, $tag, $next);
		} catch (JsonException $error) {
			throw new RuntimeException("Invalid JSON in {$file}: {$error->getMessage()}");
		}
		if (null === $after) {
			$findings[] = "Branch {$branch}: {$file} version fields do not read '{$tag}'.";
			continue;
		}
		$files[] = $file;
		$patch  .= line_diff($file, $body, $after, $head);
	}
	if ($findings) {
		return $refuse($findings);
	}

	$paths  = implode(' ', $files);
	$lines  = "grep -E '^[+-](\$|[^+-])'";
	// svn patch exits 0 when it rejects a hunk, so compare the result with the patch.
	// The checks before svn patch stop a run in another branch or a tag, a patch from an earlier run, and local changes.
	$commit = "svn info --show-item url | grep -q '/branches/{$branch}\$' && grep -qF {$bumped} post-bump.diff && [ -z \"\$(svn status -q {$paths})\" ] && svn patch post-bump.diff && [ \"\$(svn diff --internal-diff {$paths} | {$lines})\" = \"\$({$lines} post-bump.diff)\" ]"
		. " && [ \"\$(svn info --show-item revision '^/')\" = {$head} ] && svn commit -m \"Post WordPress {$tag} version bump.\" {$paths}";
	$audit  = 'php ' . escapeshellarg(__FILE__) . " --audit --tags={$tag}" . (DEFAULT_SVN === $svn_url ? '' : " --svn={$svn_url}");
	$stderr = "Branch {$branch}: {$version} -> {$bumped}\n"
		. "Newest revision: r{$head}. This patch is correct only if the bump lands as r{$revision}.\n"
		. $warning
		. "\nSave the patch as post-bump.diff in the root of a clean working copy of branches/{$branch}. Run this line there:\n\n{$commit}\n\n"
		. "If the line prints nothing, it changed no files. Make sure that you are in branches/{$branch}, that post-bump.diff is from this run, and that 'svn status -q' shows no local changes.\n\n"
		. "If it applied the patch but committed nothing, run this, then start again with a new patch:\n\nsvn revert {$paths}\n\n"
		. "If it commits a revision other than r{$revision}, the version on the branch is wrong. Correct the number in {$version_file} by hand in a new commit.\n\n"
		. ('' === $warning ? "After the commit, audit it:\n\n{$audit}\n" : "The audit cannot check this bump. After the commit, check that this prints {$revision}:\n\nsvn info --show-item last-changed-revision {$version_file}\n");
	return array('code' => 0, 'stdout' => $patch, 'stderr' => $stderr);
}

/** Injectable input and clock keep the complete CLI decision path testable offline. */
function run(array $argv, ?callable $svn = null, ?string $input = null, ?int $now = null): array {
	try {
		$options = array('svn' => DEFAULT_SVN, 'min-age' => '60s');
		$mode = null;
		$age_given = false;
		foreach (array_slice($argv, 1) as $arg) {
			if ('--help' === $arg) {
				return array('code' => 0, 'stdout' => USAGE . "\n", 'stderr' => '');
			}
			if (in_array($arg, array('--generate', '--verify', '--audit', '--post-bump'), true)) {
				if (null !== $mode) {
					throw new InvalidArgumentException('Choose exactly one mode.');
				}
				$mode = $arg;
			} elseif (1 === preg_match('/^--(branches|branch-start|branch-end|file|svn|min-age|tags)=(.*)$/D', $arg, $match)) {
				$options[$match[1]] = $match[2];
				$age_given = $age_given || 'min-age' === $match[1];
			} else {
				throw new InvalidArgumentException("Unknown argument: {$arg}");
			}
		}
		$ranged = isset($options['branch-start']) || isset($options['branch-end']);
		if ($ranged && (!isset($options['branch-start'], $options['branch-end']) || isset($options['branches']))) {
			throw new InvalidArgumentException('Use --branch-start and --branch-end together, without --branches.');
		}
		$generate = '--generate' === $mode;
		$post_bump = '--post-bump' === $mode;
		if (('--audit' === $mode || $post_bump) && $age_given) {
			throw new InvalidArgumentException("--min-age does not apply to {$mode}.");
		}
		if (isset($options['tags']) && ('--audit' !== $mode || isset($options['file']))) {
			throw new InvalidArgumentException('--tags applies only to --audit, without --file.');
		}
		if (null === $mode || (($generate || $post_bump) && ((!isset($options['branches']) && !$ranged) || isset($options['file'])))) {
			throw new InvalidArgumentException(USAGE);
		}
		$svn_url  = parse_svn_url($options['svn']);
		$min_age  = parse_duration($options['min-age']);
		$expected = $ranged ? branch_range($options['branch-start'], $options['branch-end']) : (isset($options['branches']) ? parse_branches($options['branches']) : null);
		if ($post_bump) {
			if (1 !== count($expected)) {
				throw new InvalidArgumentException('--post-bump takes exactly one branch. Each commit changes the revision number.');
			}
			return post_bump($expected[0], $svn_url, $svn);
		}
		$entries  = array();
		if ($generate) {
			foreach ($expected as $branch) {
				$entries[] = array('branch' => $branch);
			}
		} elseif (isset($options['tags'])) {
			foreach (preg_split('/[\s,]+/', trim($options['tags']), -1, PREG_SPLIT_NO_EMPTY) as $tag) {
				if (1 !== preg_match('/^(\d+\.\d+)(?:\.\d+)?$/D', $tag, $match)) {
					throw new InvalidArgumentException("Bad tag: '{$tag}'. Expected X.Y or X.Y.Z.");
				}
				$entries[] = array('branch' => $match[1], 'tag' => $tag, 'message' => null);
			}
			if (!$entries) {
				throw new InvalidArgumentException('--tags is empty.');
			}
		} else {
			if (null === $input) {
				if (isset($options['file']) && (!is_file($options['file']) || !is_readable($options['file']))) {
					throw new RuntimeException('Cannot read --file.');
				}
				$input = isset($options['file']) ? file_get_contents($options['file']) : stream_get_contents(STDIN);
				if (false === $input) {
					throw new RuntimeException('Cannot read command list.');
				}
			}
			foreach (preg_split('/\r\n|\n|\r/', $input) as $index => $line) {
				$line = trim($line, " \t");
				if ('' === $line || str_starts_with($line, '#')) {
					continue;
				}
				try {
					$entries[] = parse_command($line, $svn_url) + array('line' => $index + 1);
				} catch (InvalidArgumentException $error) {
					throw new InvalidArgumentException('Line ' . ($index + 1) . ': ' . $error->getMessage());
				}
			}
			if (!$entries) {
				throw new InvalidArgumentException('Command list is empty.');
			}
		}
		if ('--audit' === $mode) {
			return audit_tags($entries, $expected, $svn_url, $svn);
		}
		return check_tags($entries, $generate, $expected, $svn_url, $min_age, $svn, $now);
	} catch (Throwable $error) {
		return array('code' => 1, 'stdout' => '', 'stderr' => $error->getMessage() . "\n");
	}
}

function main(array $argv): int {
	$result = run($argv);
	fwrite(STDERR, $result['stderr']);
	fwrite(STDOUT, $result['stdout']);
	return $result['code'];
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
	try {
		exit(main($argv));
	} catch (Throwable $error) {
		fail($error->getMessage());
	}
}
