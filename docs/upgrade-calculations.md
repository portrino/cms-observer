# Upgrade calculations

A calculation estimates the effort and price of a major core upgrade of a
project, e.g. TYPO3 13 → 14. It starts from the project's latest report and
replaces spreadsheets that were passed from developer to developer to
project manager.

Open it from a project's page: **⋮ → Upgrade calculations**, then pick the
target major and **Start**.

![An upgrade calculation from TYPO3 13 to 14 with its timeline, positions and versions](images/upgrade-calculation.png)

## Upgrade check

For a first look without a calculation, e.g. which extensions still block an
upgrade, a TYPO3 project has **⋮ → Upgrade check**: a table of its packages
with the to-do and minimum version for every newer TYPO3 major side by side, and how
many are ready per major. From there the latest calculation for that major
opens, or a new one starts. It is judged by the same rules as the third-party
packages below, from the latest report, and saves nothing.

It also compares the project's PHP and database with the requirements of each
major from get.typo3.org. For databases only the minimum counts, as the
maximum listed there is outdated.

For a WordPress project the check compares with the latest WordPress only, as
its versions are steps of the same size (6.9 to 7.0 like 7.0 to 7.1):

- **Compatible**: the newest version is installed and tested with it
- **Update recommended**: a newer version is available
- **Not tested**: even the newest version is only tested with an older
  WordPress. Such plugins often work, but may no longer be maintained.
- **Check manually**: not on wordpress.org, e.g. premium plugins, or a theme,
  as themes don't state what they were tested with

The PHP and database minimum comes from wordpress.org. Craft CMS projects have
no check yet.

## What a calculation contains

- **Positions**: the work of the upgrade, e.g. core upgrade, PHP upgrade,
  testing. "Third-party packages" and "Custom packages" are positions too,
  their hours are the sums of those sections. Positions can be added,
  removed and reordered by dragging; the two package sums can't be removed.
  Packages can also be dragged from one package section to the other.
  The prefilled positions are named in the language of whoever starts the
  calculation; the two sums always show in the reader's language.
- **Third-party packages**: all packages but the agency's own. For
  TYPO3 each extension gets the lowest (**Minimum**) and the newest version
  (**Target**) for the target major from the TER and Packagist and a to-do: compatible, update before the core (a version supports
  both majors, e.g. in the monthly maintenance), update with the core,
  show-stopper (no version for the target yet) or check manually.
  "Replace" and "Remove" are set by hand. WordPress packages are checked
  manually for now.
  If other projects of the same CMS have estimated the package for the
  same target major, a hint below the row names the first of them (final
  versions first, then the newest). **Compare and take over** shows the row
  and a chosen estimate side by side; there the row takes over its hours
  and notes, or only its hours. Versions and to-do stay. The hint is shown
  as long as the row's hours differ from an estimate.
- **Custom packages**: the agency's own packages, published or not: their
  Composer vendor is one of the **Agency vendor names** in **Settings** (user
  menu), e.g. `portrino`. They are judged by their versions like
  third-party packages, but their upgrade is the agency's work.
- **Optional**: work offered separately, with its own sum.
- **Notes** per row, with a color: green (compatible or simple update),
  yellow (migration or manual changes needed), red (no compatible version
  yet). Notes, the calculation notes in the head and the remarks below the
  totals are written in Markdown.
  For TYPO3 a package row starts with a note and color: 0 hours and green
  when a compatible version of the package's latest compatible major is
  installed, red without a version for the target major, else the update
  with what its changelog says. So a compatible package that is a major
  behind keeps its update: after the upgrade all should be up to date. The
  changelog is the TER upload comments of the versions crossed and, with
  `GITHUB_API_TOKEN` set, their commits on GitHub marked "!!!" (ADR-0007);
  a new major of the package is yellow too. Refreshing a calculation
  judges a row anew when its preset changed since, e.g. the package was
  updated or GitHub found breaking commits; what was entered on the other
  rows stays. A row judged anew is highlighted and has to be marked
  **Checked** before the version can be saved; the notes dialog shows its
  notes of the previous version, to merge them, and the hours column what
  it was before.

Efforts are entered as minimum and maximum hours. Prices are calculated with
the maximum; the range is only shown on screen as a hint that a row was hard
to estimate. Project management is added as a share of the hours, rounded up
to whole hours.

For TYPO3 the head shows the support phases of the current and the target
major from get.typo3.org: development with its sprint releases, regular
maintenance, priority bugfixes and paid extended support (ELTS).

## Versions

Every save creates a new version with a timestamp, the name or initials of
whoever saved it and a short note what changed. Versions are never changed
afterwards. A version can be saved as final, e.g. the one sent to the
customer; later versions are still possible.

- **Compare with previous**, below the version list, shows what changed
  between two versions.
- **Edit → Refresh from report** brings the package rows up to the
  project's latest report: installed and target versions and to-dos are
  recalculated, hours, notes and "Replace" or "Remove" decisions are kept
  and rows stay in their section and place,
  packages no longer installed are left out and new ones added. Nothing is
  saved until the result is saved as a new version.
- **Preview**, next to the save button, shows the calculation as it would be
  printed, with the entries as they are in the form. Nothing is saved.
- **Print / PDF** prints the calculation with its changelog.

## Hourly rate and project management

Both are part of each version. A new calculation takes them from the
project's previous calculation, or else from the defaults in
**Settings** (user menu). No defaults are set out of the box.
