# Search API Switch

## Introduction

Drupal 12 removes the Search module from core. Sites that still serve their
site search with core Search pages have to choose: install the contributed
Search project, or move to Search API. Search API Switch makes the second
choice a guided, reviewable and reversible change instead of a weekend of
hand-built servers, indexes, views and blocks.

It reads how core Search is set up on your site, writes a plan you can review
in the UI or as Drush output, and then:

- creates (or reuses) a Search API server and a content index that mirrors
  what core indexed: the same rendered "search index" view mode, the same
  minimum word length, CJK handling and HTML tag weights, and core's content
  rankings where Search API has an equivalent;
- creates a view per content search page that answers on the core page's path
  with the same `keys` parameter, ten results per page and the same
  `?page=` pager, so existing links and bookmarks keep working;
- places the view's search form block exactly where each core search form
  block sits, in every theme, with the same region, weight, label and
  visibility rules, and renders it the way the theme renders core's search
  block (Olivero's collapsible header search included);
- writes the texts visitors see in every language the site has, from the
  same interface translations core used;
- indexes your content in batches;
- compares both engines on sample queries before anything changes for
  visitors;
- cuts over in one step, replacing any core search block placed since, and
  can then uninstall the Search module on a confirmation page of its own;
- rolls everything back, removing exactly what it created, until Search is
  uninstalled.

Every page, block, server, index and view it touches is recorded by UUID, so
a rollback never deletes or changes anything a site builder made, including
configuration rebuilt under the same machine name. The one exception is a
replacement block the switch placed: it is deleted even when edited, because
it only works with the view the rollback removes.

## Requirements

- Drupal 11.3 or later, or Drupal 12.
- [Search API](https://www.drupal.org/project/search_api) 1.43 or later.
- Views (core).
- The Search module, core on Drupal 11 or the contributed
  [Search](https://www.drupal.org/project/search) project
  (`drupal/search`) on Drupal 12, for there to be anything to switch.
- For the default database server: Search API's Database Search submodule
  (`search_api_db`). The plan installs it for you when it is available and
  records that it did, so a rollback uninstalls it again. On Drupal 12, see
  the FAQ.
- Drush 13 (Drush 14 on Drupal 12) for the command-line steps (optional).
- Any database Drupal supports (MySQL/MariaDB, PostgreSQL, SQLite), any host,
  any front-end and admin theme. The module uses the database and entity
  APIs only and writes no files.
- The Block module is optional: without it there are no blocks to replace,
  and everything else works the same.

The package includes a small submodule, **Search API Switch theme
compatibility** (`search_api_switch_theme`). The plan installs it for you; it
presents the new search form block, the form above the results and the
results page to themes the way core Search presented them, and can stay
installed after the switch, also when Search API Switch itself is
uninstalled.

## Installation

Install as you would normally install a contributed Drupal module. For
further information, see
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

```bash
composer require drupal/search_api_switch
drush en search_api_switch
```

Give the "Administer the switch to Search API" permission only to people who
may change the site's search. It is marked as restricted: it creates and
deletes configuration and can uninstall a module.

## Configuration

There is nothing to configure ahead of time. Go to
**Configuration > Search and metadata > Switch to Search API**
(`/admin/config/search/search-api-switch`) and review the plan. The options
on that page are:

- **Search API server**: create a new database server (default), or use an
  existing server such as Solr. An existing server is checked for
  reachability, used as it is, and never deleted by a rollback.
- **Search pages to switch**: every enabled content search page by default.
  Pages that show Google's results (see below) are listed too and switched
  only if you select them.
- **Languages in results**: every language, as core does, or only the
  current content language.
- **Also answer on /search**: core redirects `/search` to the default search
  page; the new search can answer there directly. Without this, `/search`
  keeps redirecting to the default page's path, which the new view answers
  after cutover, also once Search is uninstalled. (Left alone, core would
  redirect it to whichever core page is still enabled, often user search, or
  drop `/search` once none is.) That redirect is this module's: after
  uninstalling Search API Switch, `/search` answers only if the new search
  answers there.

## Usage

The switch has six steps. Each is a page in the UI and a Drush command.

1. **Plan.** Review what the switch found and what it will do. Errors (such
   as another route already using `/search/node`) must be fixed first;
   warnings say where the result differs from core. Nothing is written by
   looking at the plan.
2. **Apply.** Creates the server, index, views and blocks, all disabled for
   visitors, then indexes content in a batch. Visitors keep using core
   Search. The apply step refuses to run if the plan's fingerprint changed
   since you reviewed it.
3. **Verify.** Runs the same queries through core Search and the new view,
   as an anonymous visitor or as yourself, and reports how many of core's
   top ten results Search API also matches and how many it ranks in its own
   top ten, with the titles that differ.
4. **Cut over.** Enables the views and blocks, disables the core pages and
   blocks they replace. A core search block placed after applying, or brought
   along by a theme installed since, is replaced too. It refuses while the
   index is incomplete, the server is unreachable, a path is taken, or a
   Layout Builder layout still holds a core search block that would break.
5. **Roll back**, at any point before the last step, if needed: re-enables
   what was disabled and deletes what was created.
6. **Uninstall Search**, when the site looks right on Search API: a separate
   page that lists what goes and asks for confirmation, because it cannot be
   undone. It ends the switch, and with it the option to roll back.

### Drush

```bash
drush search-api-switch:plan                  # review (alias sas-plan)
drush search-api-switch:plan --format=json    # the same plan, for CI
drush search-api-switch:apply --fingerprint=3fa2c91b07de -y
drush search-api-switch:index                 # index what is left
drush search-api-switch:verify --min-found=80 # fail a pipeline on misses
drush search-api-switch:cutover -y
drush search-api-switch:cutover --uninstall-search -y
drush search-api-switch:rollback -y
drush search-api-switch:status --format=json
```

Plan options: `--server`, `--pages` (comma-separated), `--language=all|current`
and `--no-search-root`. `--fingerprint` takes the whole fingerprint or at
least its first 12 characters. Commands that change the site print what they
will do and ask first; `-y` answers for scripts. A refused step exits
non-zero.

### Moving off Google search

Google shuts down the Custom Search JSON API on 1 January 2027, and ends the
"search the entire web" option of Programmable Search engines the same day.
Sites whose search pages come from the
[Google JSON API](https://www.drupal.org/project/google_json_api) or
[Google Programmable Search](https://www.drupal.org/project/google_cse)
modules are core Search pages underneath, so the switch can move them too:

- The plan lists them with a warning and leaves them alone unless you select
  them (`--pages=<id>` in Drush).
- Selected, such a page gets a view on its own path (for example
  `/search/google`) that searches this site's published content, and the
  Google search blocks that submit to it (core's block or the
  Programmable Search block) are replaced like any other.
- Results change source: pages on other sites the Google engine covered, and
  files only Google indexed, are no longer found. The plan says so.
- Google is never called by this module. Verification compares only core's
  own content pages, so for a Google-only switch, try the new pages by hand.
- Uninstalling Search later also requires uninstalling those modules first;
  the cutover checks say so.

Neither Google module needs to be installed for the switch to work; when
they are absent, nothing about them appears.

### Deploying with configuration management

The record of the switch (`search_api_switch.ledger`) is configuration, on
purpose: if you apply and cut over on a development copy and deploy the
exported configuration, the record travels with what it describes, and a
rollback works on every environment. After deploying, index each
environment (`drush search-api-switch:index` or `drush search-api:index`);
cutover refuses until the index is complete. A configuration import that
uninstalls Search is allowed only when the imported record is cut over.

The other direction needs care. If you apply or cut over directly on
production, the next deployment of a sync directory exported before that
undoes the switch: the import deletes the views, index and server, re-enables
the core pages and blocks, uninstalls what the switch installed and resets
the record, consistently, but probably not what you meant. Export the
configuration after switching, or switch where the export is made. The
status report warns while the record in the sync directory differs from the
active one.

## Architecture

Design notes, for reviewers and contributors.

### Plan, then apply what was reviewed

`SiteAnalyzer` reads the live site into a plain `SiteAnalysis` snapshot:
search pages and the page that serves `/search`, every placed
`search_form_block` in every theme, Layout Builder defaults containing one,
`search.settings`, content types with the display core renders for
indexing, languages, the roles that may search, Search API servers, whether
the database backend can be installed, and what else answers on each path
(routes, views and URL aliases in every language). It never writes, and
only contacts a server the options select.

`PlanBuilder` turns the snapshot and the options into a `Plan`. It is pure
logic, unit-tested against made-up sites. The plan's fingerprint is a hash of
every decision: IDs, paths, regions, weights, the full index definition,
access, and the codes of all findings. Messages, reasons and labels are left
out because they are translated for the reader (labels through configuration
overrides), so the same plan has the same fingerprint in any interface
language, in the UI and in Drush. Content counts and findings that change
with content, such as core's own indexing progress, are left out too, so an
editor saving a node between review and apply does not invalidate the plan.
Applying rebuilds the plan from the live site and refuses unless the
fingerprint matches the reviewed one.

### What is created, and why it looks like this

- **Server**: `search_api_db` on the default connection, `min_chars` set to
  core's minimum word length, whole-word matching.
- **Index**: one `entity:node` index for every switched page, all bundles and
  languages. Fields: title (boosted like core's h1), `rendered_item` (the
  `search_index` view mode rendered as anonymous, which is what core's cron
  indexes), type, status, author, created and changed. Processors: HTML
  filter with core's tag weights mapped linearly (plain text stays 1, core's
  default h1 of 25 becomes Search API's default 5, snapped to the boost
  factors Search API offers), ignore case, tokenizer (core's minimum word size
  and CJK setting), transliteration, content access, entity status and
  highlighting. No stop words: core has none. Core's "sticky" and "promoted"
  rankings become number field boosts (1 + influence / 2); rankings without
  an equivalent ("recently created", comment counts) are listed in the plan.
  When the chosen server says a processor is discouraged (Solr does its own
  text analysis), it is left out.
- **View**: the default display holds everything; one page display answers
  on `/search/{path}` (and one on `/search` for the default page), and a
  block display provides the exposed form block. A page display cannot both
  show its form above the results and provide it as a block, which is why the
  block display exists. Pages start disabled, so the core page keeps
  answering until cutover. The fulltext filter uses `keys`, core's minimum
  length and "Multiple words" parsing; results are an ordered list of linked
  titles with highlighted excerpts and a "type - date" line, using core's
  `search-result` classes. Access is "access content" when the roles that may
  search equal the roles that may view content, and an explicit role list
  otherwise, counting what every signed-in role gets from the authenticated
  role, as core does: the view must never depend on Search's own "search
  content" permission, or uninstalling Search would delete it.
- **Blocks**: one per core search form block that submits to a switched page,
  in the same theme, region and weight, with its label and visibility
  conditions, disabled until cutover. The block form's field is labelled
  "Search", as on core's block; the form above the results keeps core's
  "Enter your keywords".
- **Translations**: for every other language the site has, the texts the
  switch wrote (title, labels, button, headings, pager, empty text) are
  translated from the site's interface translations into a configuration
  translation of the view, and each replacement block gets the translated
  title of the block it replaces. Texts an event subscriber changed are left
  to the subscriber. Configuration Translation is not required, but lets
  editors change them.

Nothing the switch creates depends on Search or its submodules. The applier
checks this after every save and stops if it is not true.

### The ledger

`search_api_switch.ledger` records the stage (`applying`, `applied`,
`cutover`, `finalized`), the options and fingerprint, every configuration
object created (name, UUID and a content hash, translations included, after
the switch last wrote it), every status the switch changed on configuration
it did not create (core pages and blocks, with the status before), and the
modules it installed. Each apply run has its own ID in the record, and every
operation of the run checks it, so a rollback between two operations of a
batch cannot leave configuration no record owns. Rollback acts only on that
record:

- created configuration is deleted only while it still has its UUID; one
  with the same name and another UUID is the site builder's, and if
  deleting what the switch made would take it along, the rollback refuses;
- configuration edited since the switch wrote it (a different hash) is kept
  unless the operator forces it, except replacement blocks, which cannot work
  without the view being removed;
- nothing is deleted while configuration the switch did not create depends on
  it, such as a view someone built on the index or an index on the server;
  this cannot be forced;
- core pages and blocks are re-enabled only if they are still as the switch
  left them;
- what replaced a core block or page that was deleted after cutover is not
  deleted unless the operator forces it: rolling back cannot restore the core
  one, and the theme would be left without a search form there (or the path
  without a search);
- a module the switch installed is uninstalled only if nothing else uses it.

Operations that can rebuild the container (installing the database backend,
uninstalling Search) run last in their step, or record their intent before
the rebuild, so no write goes through a stale service.

### Verify

`SwitchVerifier` switches to the chosen account and runs each query through
core's own plugin and through the view's default display, each only if that
account may use that page. "Matched" is the share of core's first ten results
that Search API matches at all, found by running the view once more limited to
those ten items; it is what shows misses, because both engines order equally
relevant results differently and on a large site the same query can match
hundreds of them. "Same top ten" is the share Search API also ranks in its own
first ten. Results are identified as `nid:langcode`, because both engines
treat each translation as its own result. Messages the searches add for
visitors are removed again, and the report is kept in key-value storage for
the cutover checks.

### Cutover and uninstall

Cutover looks at the site afresh. A core search block that submits to a
switched page but has no replacement yet (placed since the plan was applied,
or brought along by a theme installed since, as Olivero's header search
blocks are) gets one, recorded like the others, because the core block would
throw once its page is disabled. Then cutover enables the view pages and
replacement blocks, disables the replaced core blocks (only if they were
enabled) and the switched core pages, and rebuilds the router: Views then
owns the core paths. Each replacement is enabled before its core block is
disabled, and each change is recorded before it is made, so a cutover that
stops part-way never leaves a place without a search form, and cutting over
again finishes it. When the default page was switched without `/search`,
a route alteration keeps `/search` redirecting to that page's path, as core
did, instead of to whichever core page is left. A core search block placed
after cutover that submits to a switched page is hidden (its page's route is
gone, and it would break every page it is on), and the status report names
it.

Uninstalling Search also uninstalls its submodules (`search_node`,
`search_help`, `search_user`), and refuses if any other module requires
Search, if any uninstall validator objects, or if it would delete anything
the switch created. An uninstall validator stops anyone uninstalling Search,
or the module that provides a switched page's plugin (`search_node`, for
one), while a plan is applied but not cut over, and this module while a plan
is applied, or cut over with Search still installed: its record is what
restores the core pages.

### Theme compatibility

Themes style core's search block by its plugin ID (block templates and
preprocess, such as Olivero's collapsible header search in the primary and
secondary menu) and by its form ID (form templates and alters). A Views
exposed form block matches none of that. The `search_api_switch_theme`
submodule closes the gap for the views the switch marks:

- the form block's render array carries the plugin ID `search_form_block`,
  so block template suggestions and preprocess treat it as core's block (the
  block and its content are untouched);
- the block form gets core's treatment: a search input with a visually
  hidden "Search" label, the `form__search_block_form` template suggestion,
  and the theme's own alterations for `search_block_form`;
- the form above the results gets core's search page treatment: the
  `search-form` class, core's inline label and field (`container-inline`),
  the `form__search_form` template suggestion and the theme's own
  alterations for `search_form`. The `keys` parameter, the path and the
  pager are untouched;
- on the results page the "Search results" heading follows the form, as in
  core, instead of preceding it as Views prints a header;
- the results page is titled "Search for @keywords" once keywords are
  entered (truncated at 60 characters, as core does), and keeps the view's
  own title before that;
- the results themselves are rendered at render time through the theme hooks
  core's search page uses, built as core's content search builds them: an
  `item_list` with the suggestions `item_list__search_results__node_search`
  and `item_list__search_results` (an ordered list, with the context
  `plugin => node_search`), and one `search_result__node_search` per result
  with a result holding the link, content type label, title, node, the extra
  information other modules add through `hook_node_search_result()` (such as
  Comment's count), the Search API excerpt as the snippet, the language, and
  the author and date when the content type displays submitted information.
  A theme's `item-list--search-results.html.twig` and
  `search-result.html.twig` (Olivero's, for one) apply to the switched page
  as they did to core's. Only the page display is changed, and only when
  every result is content;
- when core Search is uninstalled, its `search_result` theme hook and
  template are gone. This module then registers an equivalent: the hook, a
  template with core's markup, and the same preprocessing (`url`, `title`,
  `snippet`, `info`, `info_split`, language attributes). Themes that override
  `search-result.html.twig` keep working, and the page never breaks. While
  Search is installed, its own hook is used and this module registers none.

None of this is stored in the views: the generated configuration is the
same with or without this module, and the views keep their own list, title
and form when it is not installed.

It has no dependency on this module and can stay installed after it.
Uninstalling it first removes its marker from the views, which then render
as ordinary views and stay enabled. (Left to core, the dependency removal
would strip the marker too, but Views disables every view it has to change
that way, and the site's search would vanish.)

### What is not done, on purpose

- **User search and help search** are not switched. Search API cannot
  reproduce core's rule that only user administrators may match email
  addresses and blocked accounts, and there is no datasource for help
  topics. Both keep working until Search is uninstalled; the plan and the
  uninstall checks say so.
- **Advanced search** (`f[]` parameters for type, language, author and term)
  is not carried over. Carrying it over would need runtime code from this
  module, which should be uninstallable once the switch is done. Old links
  with `f[]` show keyword results without those filters.
- **Keyword syntax**: Search API's "Multiple words" parsing matches all words
  and supports quoted phrases and `-excluded` words, like core; core's
  upper-case `OR` is an ordinary word in Search API.
- **Layout Builder overrides** stored per entity are not scanned; defaults are.
- **Rendering for the index**: Search API renders each node through its
  template in the `search_index` view mode, so the "Submitted by" line and the
  title heading are indexed and can appear in excerpts; core removed the
  template before indexing. Hide what you do not want in the "Search index"
  display of each content type.
- **Theming**: with the theme compatibility module, a theme's templates and
  alterations for core's search block, search page form, results list and
  search results apply to the replacement too. Theme code that reaches into
  core's form structure in other ways (for example the `basic` wrapper or the
  advanced search fields of the page form) may still need a look; the plan
  names the templates each theme ships.
- **What the results page still lacks**: core's "About searching" help link
  under the form, and its advanced search form. Core's snippet is cut from
  the rendered content (with comments added), while the snippet here is the
  excerpt Search API builds, so the wording and the highlighting can differ;
  an index whose backend returns no excerpt shows no snippet. A page whose
  results are not all content keeps the view's own list. The view's "no
  results" text is the view's own area, not core's list `#empty` text.
- **Routes by name**: disabling a core page removes its route
  (`search.view_node_search`). Menu links to that route disappear, and a
  template that builds its URL by name fails. The plan and cutover warn about
  menu links and theme templates that do; module code is not scanned. Point
  them at the path (`/search/node`), which the new view answers. Core's search
  help page (`/search/node/help`) is not replaced.

## API

### Events

Both events are dispatched through Symfony's event dispatcher. See
`search_api_switch.api.php` for examples.

- `SearchApiSwitchEvents::PLAN_ALTER` (`PlanAlterEvent`): add findings to a
  plan. An error stops it from being applied. Plans are rebuilt right before
  applying, so subscribers must be deterministic.
- `SearchApiSwitchEvents::DEFINITION_ALTER` (`DefinitionAlterEvent`): adjust
  the values of the server, index, view or block before it is created, at
  apply (and, for blocks placed late, at cutover). IDs cannot change. What
  is created is recorded and rolled back as usual. Texts a subscriber changes
  are not overwritten by the switch's translations.

### Services

- `search_api_switch.planner` (`SwitchPlanner`): `plan(PlanOptions)`.
- `search_api_switch.applier` (`SwitchApplier`):
  `applyAll(options, fingerprint)`.
- `search_api_switch.indexer` (`SwitchIndexer`): `indexAll(batch_size)`.
- `search_api_switch.verifier` (`SwitchVerifier`): `verify(queries, account)`.
- `search_api_switch.cutover` (`SwitchCutover`): `checks(uninstall)`,
  `execute(uninstall)`.
- `search_api_switch.rollback` (`SwitchRollback`): `checks(force)`,
  `execute(force)`, which returns what could not be finished after the
  rollback itself, such as a module that could not be uninstalled.
- `search_api_switch.ledger` (`SwitchLedger`): the record.

Refusals throw `SwitchException`, whose `reason()` is the translated
explanation and whose message is the English one for logs.

## Troubleshooting

- **"The site or the options changed since the plan was reviewed."** Another
  change (a block moved, a page added) happened between review and apply.
  Review the plan again; that is the point of the check.
- **The plan says a path is already used.** Another route, view or URL alias
  answers on `/search/node` (or the page's path). Resolve it, or change the
  core search page's path, and plan again.
- **Cutover refuses: the index is incomplete.** Use "Index the remaining
  items" on the Plan tab, `drush search-api-switch:index`, or let cron run.
- **Cutover refuses because of Layout Builder.** Replace the core search form
  block in that layout with the view's "Exposed form" block first.
- **Verification shows queries "found only by core".** Look at the titles
  listed under "Differences". Common causes: content of a type rendered
  without its text in the `search_index` view mode, or a minimum word length
  difference on an existing server.
- **Rollback refuses because a core search block or page was deleted.** The
  switch disabled it at cutover and someone deleted it since. Place a core
  search form block where you want one (or create the search page again) and
  delete the replacement block yourself, or roll back with `--force` (the
  option to delete edited configuration) to remove the replacement anyway.
- **Rollback refuses because something depends on the switch.** Someone
  built on what the switch created (a view on its index, an index on its
  server). Remove that, or keep the switch.
- **"Applying did not finish."** A step failed part-way; everything created
  so far is recorded. Roll back, fix the cause shown, and apply again.
- **Cutover says a core search block was placed after the plan was
  applied.** It is replaced at cutover like the others; nothing to do unless
  you did not mean to place it.
- **The status report names core search blocks placed after cutover.** They
  do not use the new search: place the view's "Exposed form" block instead.
  Those that submit to a switched page are hidden until then.
- **The status report says the configuration export differs.** The sync
  directory holds an older stage of the switch; export the configuration
  before the next deployment (see "Deploying with configuration management").

## FAQ

**Is anything changed for visitors before cutover?**
No. Applying creates everything disabled; core Search keeps answering on its
paths until you cut over.

**Can I edit the view or index after applying?**
Yes. The switch notices edits and keeps them: a rollback then refuses unless
you tell it to delete edited configuration.

**Can I uninstall this module afterwards?**
Yes, once Search is uninstalled (or the switch is rolled back). What it built
stays, and so does the theme compatibility module. If the new search does not
answer on `/search` itself, the redirect from `/search` to the switched page
goes with this module. It refuses while a plan
is applied, and after cutover while Search is still installed, because its
record is what restores the core pages.

**Does it work on Drupal 12?**
Yes, with the contributed Search project (`drupal/search`) installed: the
test suites run on Drupal 12.0.0-beta2 with Search 1.0.0 and Search API
1.43. One catch is Search API's, not this module's: its Database Search
submodule in 1.43 still declares `^10.2 || ^11`, so Drupal 12 refuses to
install it, although Search API itself and its development branch support
12. Until a Search API release includes that, the plan says why it cannot
create a database server, and you can choose an existing server (for
example Solr). The tests make the submodule installable, as the development
branch declares, to run the database path end to end.

**What about Solr?**
Choose an existing Solr server in the options. Text processing that Solr does
itself is left out of the index.

## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
