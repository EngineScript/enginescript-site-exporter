---
name: "Full Export Test Failure"
about: "Automated issue created when the full export test fails"
title: "Full Export Test Failure - {{ env.BROWSER }} / {{ env.DATABASE }} / {{ env.FAILURE_STAGE }}"
labels: ["bug", "testing", "automated"]
assignees: []
---

## Full Export Test Failure

The full export test failed. A failure while installing the browser or starting the test servers does not mean the plugin is broken.

**Failure stage:** `{{ env.FAILURE_STAGE }}`

### Details

- **Browser:** {{ env.BROWSER }}
- **Database of the exported site:** {{ env.DATABASE }}
- **Node.js Version:** {{ env.NODE_VERSION }}
- **Test Date:** {{ date | date('YYYY-MM-DD HH:mm:ss') }}
- **Workflow Run:** [View detailed logs]({{ env.WORKFLOW_URL }})
- **Run ID:** {{ env.RUN_ID }}

### What the job runs

`tests/e2e/docker-site.sh` starts a disposable WordPress site with content that is easy to lose, and an empty server. `tests/e2e/export.browser.js` then exports the site on the plugin's screen, downloads the archive, restores it on the empty server, and compares every file and database row with the original.

The run's artifact holds the results file, and a screenshot when the test stopped on a page. It never holds the export.

### Next Steps

1. Find the failed stage above and read that step's log.
2. If a check failed, read its `FAIL` line in the results file; it names the check and what differed.
3. Run the same test locally (see `tests/e2e/README.md`), fix the code or the test, then re-run the workflow.

This issue was automatically created by the CI/CD pipeline.
