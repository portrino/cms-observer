# Data sources

The Observer rates every report against data it syncs from public sources,
see [scheduled syncs](configuration.md#scheduled-syncs). Until a source was
synced at least once, the matching status stays "unknown" (gray), never
"secure".

| What | Source | Insecure when | Outdated when |
|---|---|---|---|
| TYPO3 core | [get.typo3.org](https://get.typo3.org/) and the [Packagist](https://packagist.org/) security advisories of `typo3/cms` and `typo3/cms-*` | the version is no longer maintained, a newer security release exists or an advisory affects it | a newer release exists |
| TYPO3 extensions | [TER](https://extensions.typo3.org/), [Packagist](https://packagist.org/) (by the Composer name) and the [TYPO3 security advisories](https://typo3.org/help/security-advisories) | the TER marks the exact version insecure or an advisory affects it | the TER or Packagist has a newer version that runs on the site's TYPO3 |
| WordPress core | [wordpress.org](https://wordpress.org/download/releases/) | wordpress.org marks the version insecure | a newer release exists |
| WordPress plugins | [Wordfence Intelligence](https://www.wordfence.com/threat-intel/) and [wordpress.org](https://wordpress.org/plugins/) | a Wordfence vulnerability affects the version | wordpress.org has a newer version |
| WordPress themes | [Wordfence Intelligence](https://www.wordfence.com/threat-intel/) and [wordpress.org](https://wordpress.org/themes/) | a Wordfence vulnerability affects the version | wordpress.org has a newer version (unknown for themes not on wordpress.org) |
| Craft CMS core | [Packagist](https://packagist.org/packages/craftcms/cms), its [security advisories](https://packagist.org/packages/craftcms/cms/advisories) and [endoflife.date](https://endoflife.date/craft-cms) | the major is past end of life or an advisory affects the version | a newer release exists in the major |
| Craft plugins | [Packagist](https://packagist.org/) and its security advisories, by the plugin's Composer name | an advisory affects the version | Packagist has a newer version that installs on the site's Craft CMS |
| PHP | [endoflife.date](https://endoflife.date/php) | the cycle is past end of life or misses a security release | a newer release exists in the cycle |
| MariaDB, MySQL, PostgreSQL | [endoflife.date](https://endoflife.date/) | the cycle is past end of life | a newer release exists in the cycle |

Informational Wordfence entries (without real-world impact) are ignored.
Authors often update the TER late or never, so TYPO3 packages are also
checked against Packagist (ADR-0006). The TYPO3 majors of a Packagist
version come from its requirements of the core packages (`typo3/cms-*`):
a major counts when every one of them admits it. A version in both sources
takes its majors from Packagist, its security flag from the TER.
Packages that aren't on the TER, wordpress.org or Packagist, e.g. a site's own
extensions, stay "unknown". So do TYPO3 extensions and Craft plugins installed
from a branch like `dev-main`; for such TYPO3 extensions the TER and Packagist
aren't even asked, unless another project reports a release of them.

![A project rated against these sources: PHP, database, core releases and the versions of a package](images/project.png)

## How a site is rated

In the project list a row is marked red when the core or a package is
insecure. PHP and the database have an icon of their own and never mark the
row: on shared hosting the site's maintainers often can't change these
versions. The security filter lists such projects separately.

The same icon turns red when a site reports an application context that
doesn't start with `Production`, e.g. `Development` in TYPO3 or the
environment type `staging` or `development` in WordPress: reports only come
from the production URL, where such a context can show error details and
debug output to the public.

A new finding (something that wasn't insecure before) also triggers the
[security mail](configuration.md#email) and an entry in the project's history.
When the core, PHP, database or application context is fine again, the
history records that too, without a mail.

The core section of a project says why its version is insecure: the
advisories that affect it, or the end of its major's support (TYPO3: the end
of public maintenance on get.typo3.org, also for public releases of a major
in ELTS; Craft CMS: endoflife.date). wordpress.org only marks a version
insecure, without a reason. The TYPO3 core advisories come from Packagist,
for `typo3/cms` and every `typo3/cms-*` package, merged by bulletin id or
CVE. A security release of get.typo3.org only flags the earlier patch
releases of its own line, so the advisories also catch e.g. the sprint
releases before an LTS. They may concern a system extension the site
doesn't use: the client doesn't report system extensions.

The **Packages** page lists every package across all projects, with the
version each project runs and its update and security status, e.g. to find
all sites affected by a new advisory.

![The packages page with the projects running bootstrap_package](images/packages.png)

## Licenses

The Wordfence and MITRE data comes with license terms that require their
copyright notices next to the data; the dashboard shows them with every
vulnerability.
