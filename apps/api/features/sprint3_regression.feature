@sprint3 @regression @isolated
Feature: Sprint 3 - Review, lifecycle and traceability
  Scenarios delegate to named Laravel feature tests with actual assertions.
  External service responses are simulated where specified by the regression.

  Scenario: UC06 Approval synchronizes GitHub and makes issue ready for merge
    Given the isolated regression "PullRequestReviewTest::test_approve_happy_path_syncs_github_and_sets_ready_for_merge"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC06 Requested changes return the backlog to in progress
    Given the isolated regression "PullRequestReviewTest::test_request_changes_syncs_github_and_returns_backlog_to_in_progress"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC06 Reject self-review by pull request author
    Given the isolated regression "PullRequestReviewTest::test_self_review_by_the_pull_request_author_is_rejected"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC06 Preserve review without reporting false success if GitHub fails
    Given the isolated regression "PullRequestReviewTest::test_failed_github_sync_stores_the_review_without_a_fake_success"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC06 Signed merged event marks the issue done
    Given the isolated regression "GitHubWebhookTest::test_signed_pull_request_merged_event_marks_issue_done"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC06 Closed unmerged pull request does not mark issue done
    Given the isolated regression "GitHubWebhookTest::test_closed_pull_request_without_merge_is_not_marked_done"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: History returns the complete case chain
    Given the isolated regression "PullRequestReviewTest::test_history_returns_the_full_case_chain"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: History shows confirmed links and latest override without invented events
    Given the isolated regression "PullRequestReviewTest::test_history_exposes_confirmed_links_and_latest_override_without_inventing_events"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: History preserves distinct verified HEADs and deduplicates retries
    Given the isolated regression "PushVerificationTest::test_history_retains_distinct_verified_heads_and_deduplicates_retries"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: History preserves old backlog when recurrence has dated new evidence
    Given the isolated regression "MaintenanceCaseMatchingTest::test_recurrence_requires_dated_novel_evidence_and_preserves_old_backlog"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: History rejects anonymous access and unknown case identifiers
    Given the isolated regression "PullRequestReviewTest::test_history_requires_authentication_and_rejects_unknown_cases"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests
