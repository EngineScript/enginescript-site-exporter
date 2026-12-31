---
name: "WordPress Version Compatibility Test Failure"
about: "Automated issue created when WordPress version compatibility tests fail"
title: "WordPress Compatibility Failure - {{ env.FAILED_SUMMARY }}"
labels: ["bug", "compatibility", "wordpress-version"]
assignees: []
---

## WordPress Version Compatibility Test Failed

At least one compatibility job failed. An installation or bootstrap failure is not proof of plugin incompatibility.

**Failed jobs, each with its first failed step:**

{{ env.FAILED_LIST }}

**Failure Details:**

- **Workflow Run:** [View Details]({{ env.WORKFLOW_URL }})
- **Run ID:** {{ env.RUN_ID }}

**What happened:**
Inspect the failed step of each job above and its log. Diagnose infrastructure separately from failed test assertions.

**What needs to be done:**

1. Review the test output in the failed workflow run
2. Identify compatibility issues with the WordPress versions above
3. Fix any deprecated function calls or API usage
4. Ensure plugin works correctly with these WordPress versions
5. Update plugin compatibility metadata if needed
6. Re-run the failed jobs to validate the fix

**Potential Issues:**

- Deprecated WordPress functions
- Changed WordPress APIs
- PHP version incompatibilities with a WordPress version
- Plugin initialization problems

**Resources:**

- [WordPress Backward Compatibility](https://developer.wordpress.org/plugins/plugin-basics/determining-plugin-and-content-directories/)
- [WordPress Deprecated Functions](https://developer.wordpress.org/reference/functions/)

This issue was automatically created by the CI/CD pipeline.
