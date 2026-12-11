---
name: "Unit Test Coverage Failure"
about: "Automated issue created when the unit test coverage job fails"
title: "Unit Test Coverage Failure - {{ env.FAILURE_STAGE }}"
labels: ["bug", "testing", "automated"]
assignees: []
---

## Unit Test Coverage Failure

The unit test coverage job failed. A setup or installation failure does not mean that coverage dropped.

**Failure stage:** `{{ env.FAILURE_STAGE }}`

### Details

- **PHP Version:** {{ env.PHP_VERSION }}
- **Workflow Run:** [View detailed logs]({{ env.WORKFLOW_URL }})
- **Run ID:** {{ env.RUN_ID }}

### What the job runs

The job runs the unit suite of `phpunit.xml` with PCOV and writes a coverage report. The step "Check line
coverage" fails when the suite covers less of the production lines than `MINIMUM_LINE_COVERAGE` in the job
requires. The generated WordPress integration tests are not part of this measurement. The job keeps the report
as the `coverage-php` artifact, and the Coverage Upload job sends it to Codacy.

### Next Steps

1. Find the failed stage above and read that step's log.
2. If the stage is `run_unit_tests_with_coverage`, a unit test failed; fix the code or the test.
3. If the stage is `check_line_coverage`, add unit tests for the new or changed code. The coverage report is in
   the job log and in the `wp-compat-unit-coverage` artifact.
4. If the stage is `keep_php_coverage`, the coverage report could not be stored as an artifact; the tests and
   the minimum coverage passed.
5. Re-run the workflow.

This issue was automatically created by the CI/CD pipeline.
