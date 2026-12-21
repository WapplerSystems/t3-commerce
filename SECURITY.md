# Security policy

ws_commerce handles orders, customer data and payments. Please report vulnerabilities privately, never in a public
issue, pull request or forum post.

## Supported versions

| Version | TYPO3 | Supported |
|---------|-------|-----------|
| 14.x (branch `release/v14`) | 14.3 LTS | yes |
| older | – | no |

Fixes go into the latest 14.x release; there are no backports to older releases.

## Reporting a vulnerability

1. **GitHub (preferred):** open a private report under
   [Security → Report a vulnerability](https://github.com/WapplerSystems/t3-commerce/security/advisories/new).
   Only the maintainers see it; the fix, the discussion and the advisory stay in that thread.
2. **TYPO3 Security Team:** as an extension in the TYPO3 Extension Repository, ws_commerce is covered by the
   [TYPO3 Security Team](https://typo3.org/community/teams/security) – write to security@typo3.org if you prefer
   them to coordinate. They publish fixed vulnerabilities as TYPO3-EXT-SA bulletins.

Please include the affected version, the steps or a request that shows the problem, and what an attacker gains. A
proof of concept against your own installation is welcome; please do not test against shops you do not operate.

What happens then: we confirm the report, fix it in a private fork, release a new version and publish a GitHub
security advisory (with a CVE where it applies) and – for TER releases – a TYPO3-EXT-SA together with the TYPO3
Security Team. Unless you want otherwise, the advisory credits you.

## Especially interesting

- prices, discounts, coupons or totals a customer can change (cart, checkout, REST API)
- access to orders, invoices, downloads, addresses or carts of other customers – including guest orders
- payment state that can be faked: webhooks, return URLs, amount checks of the providers
- SQL injection, XSS, open redirects, SSRF, path traversal, CSRF on state-changing endpoints
- personal data in logs, exports, feeds or e-mails where it does not belong
- the backend modules: actions that do not check the editor's permissions

## For maintainers: how the code is checked

The workflow [`.github/workflows/security.yml`](.github/workflows/security.yml) runs the checks of
[wapplersystems/typo3-security](https://github.com/WapplerSystems/typo3-security) on every push, every pull request
and weekly (so new advisories and new rules show up without a commit), plus the unit and functional tests:

- `composer audit` – known vulnerabilities of the dependencies
- Psalm taint analysis – request data into SQL, HTML, redirects, outgoing requests, files, shell; the sinks of TYPO3
  and Doctrine come from the package (e.g. `QueryBuilder::orderBy()` takes the direction as raw SQL,
  `ExpressionBuilder::eq()` the value). Configuration: `Build/psalm/psalm.xml`
- PHPStan (`Build/phpstan/phpstan.neon`)
- Semgrep: PHP, OWASP Top 10, secrets, GitHub Actions, and the package's rule for raw SQL in TYPO3 and Doctrine
  queries – values from parameters, getters or the request glued into SQL fragments, ordering keys, raw predicates or
  Doctrine's query builder. It covers what Psalm cannot follow, e.g. an Extbase demand object. A safe line gets
  `// nosemgrep: typo3-raw-sql-from-input` with the reason above it.

Locally: `composer install` (into `.Build/`), then `composer security`.

A new finding fails the build. It goes into a baseline (`Build/psalm/baseline.xml`, `Build/phpstan/baseline.neon`)
only after review, i.e. when the source is shown not to be user input or the value is escaped on the way – otherwise
it is fixed. Neither tool replaces a review: Psalm does not follow Extbase action arguments (the property mapper),
and the Semgrep rule sees one function at a time.
Actions are pinned to commit SHAs; Dependabot updates them.
