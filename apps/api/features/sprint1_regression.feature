@sprint1 @regression @isolated
Feature: Sprint 1 - Analisis feedback and data integrity
  Scenarios delegate to named Laravel feature tests with actual assertions.
  External service responses are simulated where specified by the regression.

  Scenario: Reject invalid CSV before requesting analysis
    Given the isolated regression "AnalysisFlowTest::test_invalid_csv_is_rejected_before_calling_service"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: Retry a failed analysis without partial cases
    Given the isolated regression "AnalysisFlowTest::test_service_failure_then_retry_recovers_without_partial_cases"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: Keep identity and version ledger unchanged on canonical replay
    Given the isolated regression "ReviewIdentityLedgerTest::test_canonical_replay_does_not_add_ledger_or_job"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests

  Scenario: Separate review identities across apps and owners
    Given the isolated regression "ReviewIdentityLedgerTest::test_same_source_id_in_different_apps_and_owners_stays_separate"
    When I execute its Laravel feature test
    Then the regression passes with executed assertions and no skipped tests
