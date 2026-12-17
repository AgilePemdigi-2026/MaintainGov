@sprint2 @regression @isolated
Feature: Sprint 2 - Maintenance case, backlog, issue and pull request
  Scenarios delegate to named Laravel feature tests with actual assertions.
  External service responses are simulated where specified by the regression.

  Scenario: UC02 Display the source reviews of a maintenance case
    Given the isolated regression "MaintenanceCaseValidationTest::test_detail_case_menampilkan_ulasan_sumber"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC02 Accept a case and create exactly one backlog
    Given the isolated regression "MaintenanceCaseValidationTest::test_keputusan_ya_membentuk_lima_kolom_wajib_dan_satu_backlog"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC02 Reject a case without creating a backlog
    Given the isolated regression "MaintenanceCaseValidationTest::test_keputusan_tidak_mengubah_status_tanpa_backlog"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC02 Reject duplicate validation of an accepted case
    Given the isolated regression "MaintenanceCaseValidationTest::test_keputusan_ya_pada_case_sudah_valid_ditolak_409"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC03 Sort backlog by effective priority and case identifier
    Given the isolated regression "MaintenanceBacklogTest::test_list_urutan_skor_efektif_lalu_case_id"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC03 Filter backlog by Ready for Merge
    Given the isolated regression "MaintenanceBacklogTest::test_ready_for_merge_filter_accepts_status_and_returns_only_matching_rows"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC03 Persist edits and return the same values on read
    Given the isolated regression "MaintenanceBacklogTest::test_patch_lalu_get_membaca_kembali_nilai_sama"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC03 Allow developers to read but not edit backlog
    Given the isolated regression "MaintenanceBacklogTest::test_developer_dapat_membaca_tetapi_tidak_dapat_mengubah_backlog"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC04 Claim the issue and transition to in progress
    Given the isolated regression "MaintenanceIssueClaimTest::test_claim_assigns_developer_and_transitions_to_in_progress"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC04 Reject a second claim without reassigning the issue
    Given the isolated regression "MaintenanceIssueClaimTest::test_second_claim_returns_409_with_srs_message_and_does_not_reassign"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC04 Retry branch creation as the assigned developer
    Given the isolated regression "MaintenanceIssueClaimTest::test_assignee_can_retry_branch_preparation"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC04 Verify push using branch and commit evidence
    Given the isolated regression "PushVerificationTest::test_manual_verification_uses_github_branch_and_commit_as_proof"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC04 Keep issue in progress if the source branch is missing
    Given the isolated regression "PushVerificationTest::test_branch_not_found_returns_422_and_keeps_issue_in_progress"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC05 Submit a pull request and persist GitHub metadata
    Given the isolated regression "PullRequestCreationTest::test_valid_submission_creates_a_real_github_pull_request_and_persists_metadata"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC05 Return the same pull request on idempotent retry
    Given the isolated regression "PullRequestCreationTest::test_duplicate_submission_with_same_idempotency_key_returns_the_same_pull_request"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC05 Reject PR submission before verified push
    Given the isolated regression "PullRequestCreationTest::test_issue_without_verified_push_returns_409"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC05 Require reverification after source HEAD changes
    Given the isolated regression "PullRequestCreationTest::test_changed_source_head_requires_reverification_and_returns_409"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: UC05 Never report a failed GitHub submission as successful
    Given the isolated regression "PullRequestCreationTest::test_github_create_failure_is_not_reported_as_success"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests
