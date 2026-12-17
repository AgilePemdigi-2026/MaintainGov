# Executable BDD coverage (all sprints)

Run from `apps/api`:

```sh
php -d memory_limit=512M vendor/behat/behat/bin/behat --format=pretty
```

The nine original `@http` acceptance scenarios require a disposable seeded
Laravel HTTP API, queue, and analysis model. Never point them at production.
GitHub writes must remain disabled for the HTTP environment.

The additional 33 `@isolated` scenarios delegate to individually named
Laravel feature tests through the Behat context. They run in separate PHP
processes on fresh in-memory SQLite databases. Each requires a successful
PHPUnit exit status, exactly one matching JUnit testcase, positive assertion
count, and no skipped, incomplete, failed or risky test. The underlying
feature tests simulate external responses where appropriate; these scenarios
do not assert real GitHub write operations or real NLP model quality.

| Sprint | Added scenarios | Coverage |
| --- | ---: | --- |
| 1 | 4 | CSV validation, recovery, review identity and canonical replay |
| 2 | 18 | UC02–UC05: case, backlog, issue, push verification, PR |
| 3 | 11 | UC06: review, merge lifecycle, status and history |
| Total added | 33 | 99 Behat steps |

Together with the original suite: 42 scenarios and 140 steps (expected
inventory, not an execution result).

To run only the new scenarios without starting HTTP services:

```sh
php -d memory_limit=512M vendor/behat/behat/bin/behat --tags=@isolated --format=pretty
```

The existing CI integration job discovers all feature files automatically.
Live browser UAT, concurrency testing, MariaDB regression and GitHub live
write verification are separate evidence; no claim of complete SRS coverage
or production readiness follows from BDD alone.
