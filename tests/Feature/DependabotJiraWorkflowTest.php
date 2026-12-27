<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Yaml\Yaml;

/*
 * The dependabot-jira workflow sends its API calls to the JIRA_BASE_URL secret, which with
 * a scoped token is a gateway address that cannot open a work item in a browser. This runs
 * the step that creates the work item, with stand-ins for curl, gh and date, so nothing
 * reaches Jira or GitHub.
 */

test('the link to a new work item opens the Jira site, not the address the API calls use', function () {
    $workflow = Yaml::parse(File::get(base_path('.github/workflows/dependabot-jira.yml')));
    $step = collect($workflow['jobs']['jira']['steps'])->firstWhere('name', 'Create the Dependency Update');
    $directory = sys_get_temp_dir().'/dependabot-jira-'.uniqid();
    File::ensureDirectoryExists("{$directory}/bin");

    foreach ([
        'curl' => 'echo "$*" >> "$FAKE_LOG"; echo \'{"key":"ACME-7"}\'',
        'gh' => 'echo "[]"',
        'date' => 'echo 26-10-31',
    ] as $program => $script) {
        File::put("{$directory}/bin/{$program}", "#!/bin/bash\n{$script}\n");
        chmod("{$directory}/bin/{$program}", 0755);
    }

    $gateway = 'https://api.atlassian.com/ex/jira/cloud-id';

    $result = Process::path($directory)
        ->env([
            ...$workflow['env'],
            'JIRA_SITE_URL' => 'https://acme.atlassian.net',
            'JIRA_BASE_URL' => $gateway,
            'JIRA_EMAIL' => 'someone@example.test',
            'JIRA_API_TOKEN' => 'token',
            'GITHUB_REPOSITORY' => 'acme/acme-tracker',
            'GITHUB_OUTPUT' => "{$directory}/output",
            'GITHUB_STEP_SUMMARY' => "{$directory}/summary",
            'PR_NUMBER' => '1',
            'PR_CREATED_AT' => '2026-10-31T00:00:00Z',
            'ECOSYSTEM' => 'composer',
            'GROUP' => 'composer',
            'DEPENDENCIES' => '[{"dependencyName":"a/b","prevVersion":"1.0.0","newVersion":"1.1.0"}]',
            'EPIC_KEY' => '',
            'FAKE_LOG' => "{$directory}/log",
            'PATH' => "{$directory}/bin:".getenv('PATH'),
        ])
        ->run([(new ExecutableFinder)->find('bash'), '-e', '-c', $step['run']]);

    $summary = File::exists("{$directory}/summary") ? File::get("{$directory}/summary") : '';
    $calls = File::exists("{$directory}/log") ? File::get("{$directory}/log") : '';
    File::deleteDirectory($directory);

    expect($result->successful())->toBeTrue($result->errorOutput().$result->output())
        ->and($summary)->toContain('[ACME-7](https://acme.atlassian.net/browse/ACME-7)')
        ->and($calls)->toContain("{$gateway}/rest/api/3/issue");
})->skip(fn () => (new ExecutableFinder)->find('jq') === null, 'jq is not installed');
