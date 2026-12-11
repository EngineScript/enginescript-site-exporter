---
name: "Coverage Upload Failure"
about: "Automated issue created when the coverage reports could not be sent to Codacy"
title: "Coverage Upload Failure - {{ env.FAILURE_STAGE }}"
labels: ["bug", "testing", "automated"]
assignees: []
---

## Coverage Upload Failure

The Coverage Upload job could not send this commit's coverage to Codacy. The tests and the coverage minimums
passed: this job runs only after the Unit Test Coverage and JavaScript Tests jobs have both succeeded.

**Failure stage:** `{{ env.FAILURE_STAGE }}`

### Details

- **Workflow Run:** [View detailed logs]({{ env.WORKFLOW_URL }})
- **Run ID:** {{ env.RUN_ID }}

### What the job runs

The job downloads the PHP report (`coverage-php`, `clover.xml`) and the JavaScript report
(`coverage-javascript`, `lcov.info`) that the two test jobs keep, sends each to Codacy as a partial report,
and then tells Codacy that the commit's reports are complete.

### Next Steps

1. Find the failed stage above and read that step's log.
2. If the stage is `download_coverage_reports`, a report artifact is missing; check the "Keep the PHP coverage
   report" and "Keep the JavaScript coverage report" steps of the two test jobs.
3. If the stage is `upload_coverage`, check that the `CODACY_PROJECT_TOKEN` secret holds a current repository
   API token from Codacy (the repository's Settings > API tokens; Codacy shows a new token once, and each one
   expires within a year), and read the step's log for the reporter's error.
4. Re-run the workflow.

This issue was automatically created by the CI/CD pipeline.
