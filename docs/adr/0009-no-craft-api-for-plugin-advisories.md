# ADR-0009: No Craft API or Craft feeds for plugin advisories

- Status: Rejected
- Date: 2026-12-14
- Deciders: Maintainers

## Context

ADR-0005 rates Craft core and plugins from Packagist security advisories
and names the gap that Packagist doesn't mark a release as critical.
Craft has two more public sources:

- The Atom feeds `https://feeds.craftcms.com/critical.atom` (the last
  20 critical releases of core and Plugin Store plugins, about two
  weeks, linked to `https://plugins.craftcms.com/<handle>` or
  `https://craftcms.com` for the core) and
  `https://feeds.craftcms.com/cms.atom` (the last 20 core releases).
- The undocumented API behind the Plugin Store (`api.craftcms.com`),
  which ADR-0005 turned down:
  `/v1/plugin-store/plugins-by-handles?pluginHandles=<a>,<b>` gives the
  numeric Plugin Store `id`, `packageName`, `version` and `lastUpdate`
  per handle (150 handles in one request worked, unknown handles are
  left out without an error), and
  `/v1/plugin/<id>/changelog?cmsConstraint=^5.0` every release with
  `critical` and `securityAdvisories` (GHSA id, severity, affected
  versions). There is no such changelog for the core.

The client reports each plugin's handle, so both could be matched to
the sites' plugins without a client change. The proposal was to read
plugin advisories from the changelogs, as advisories published only in
a plugin's GitHub repository seemed to be missing on Packagist.

## Decision

The Observer stays with Packagist for Craft advisories and reads
neither the Craft API nor the Craft feeds.

Packagist imports the advisories from the plugins' GitHub repositories
too (source `GitHubRepository`, with the GHSA id in `sources`). On
2026-12-14 it listed the same advisories as the Craft API for every
plugin checked, e.g. both advisories of `verbb/wishlist`, the fix in
`verbb/formie` 3.3.0 and the one in `craftcms/commerce` 5.7.10, each
reported on the day of the critical release. The supposed gap came
from a local database in which no site reported these plugins, so the
advisory sync hadn't asked for them.

What remains is the `critical` flag. It is set by the plugin author and
doesn't always mean a vulnerability, so it could only add a note, not
an insecure rating. That doesn't justify an undocumented API behind
Cloudflare's bot detection, a further table and sync.

## Consequences

- Positive: No new external dependency; Craft ratings keep one source
  for advisories.
- Negative: A critical release without an advisory on Packagist isn't
  shown.
- Neutral: Reconsider when critical Craft releases are found that never
  get an advisory on Packagist; the endpoints above are the starting
  point. Since 2026-12-10 Craft Console shows critical updates and
  advisories for the Craft installs of an account, built from Craft's
  own update checks, for Craft only.

## Alternatives considered

- Advisories and critical flags from the Craft API changelogs, with the
  Plugin Store id stored per handle and changelogs fetched when
  `lastUpdate` changes: the advisories duplicate Packagist's.
- `critical.atom` as a note for core and plugins: covers about two
  weeks, and the advisory on Packagist usually arrives the same day.
- Sending Craft's own `hasCritical` from the client (turned down in
  ADR-0005): the rating would come from the site.

## Links

- [ADR-0001](0001-record-architecture-decisions.md)
- [ADR-0005](0005-craft-cms-client.md)
- [Packagist security advisories API](https://packagist.org/apidoc#list-security-advisories)
- [Craft CMS critical releases feed](https://feeds.craftcms.com/critical.atom)
- [Craft Console dashboard](https://craftcms.com/blog/craft-console-dashboard)
