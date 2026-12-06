# Agent Guide

`drago-ex/project-static-page` (type drago-tools-resource, PHP >=8.3 <9): static pages with their own URL and an
optional front menu item, managed in the administration. The workspace rules are in `../AGENTS.md`; dependencies
are in `composer.json`.

## Layout
- `migrations/001_page.sql`: `static_page` (slug unique, title, description, content, status draft/published,
  `in_menu`, `menu_position`).
- `resources/app/Model/Page`: `PageRepository` (published pages for the front), `PageSlugs`, `PageMenu`.
- `resources/app/Presentation/Backend/Page`: `PagePresenter`, `Component/Page` (`PageControl`, `page.latte`),
  `PageMenu` (the `MenuProvider` of drago-ui, item `page`, section `content`, order 50), `acl.neon`, `Translate/cs.neon`.
- `resources/app/Presentation/Front/Page`: `PagePresenter`, `PageRouter`, `8.conf.neon`, `acl.neon`.
- `tests/`: Nette Tester without a database.

## How it works
- Front: `PageRouter` (added in `8.conf.neon`, loaded before the front router in `9.conf.neon`) matches
  `[<lang>/]<slug>` only for published slugs, checked by `PageSlugs` (cached). There is no page listing; drafts
  give 404. `Front:Page` is allowed to guests on the whole resource.
- `PageControl::isReservedSlug()` asks the router and the presenter factory whether `/slug` already leads to
  another presenter and refuses such a slug.
- `PageMenu` caches the menu pages (`PageRepository::getMenuPages()`, slug => title). The package has no front
  layout; project-front-ui prints them in its navbar. The page of the website is `article.blog-article` with the text
  in `blog-content` (the compostrap module `blog`, imported by `front.scss` of project-front-ui; without it the project imports it, README Assets). `PageControl` cleans `PageSlugs` and `PageMenu` after save
  and delete.
- The description is set as `$description`, which the front layout prints as meta description.
- Content is Texy converted by `Drago\Texy\TexyFormatter` (safe tags, http(s)/mailto links, headings from `<h2>`,
  highlighted code), so the template prints it with `|noescape`. `8.conf.neon` registers `TexyExtension` as
  `texy` (other packages register the same entry); `PageControl` takes the toolbar and the preview from
  `Drago\Texy\TexyToolbar`.
- `BaseControl` uses the `Dialog` trait of drago-ui: `getDialogId()` gives `$offcanvasId`/`$modalId` of the
  widgets `@dialog-offcanvas`/`@dialog-modal`, `openOffcanvas()`/`openModal()` open them after a signal,
  `closeDialogs()` closes them.
- The form fields are listed in `page.latte`, so a new field must be added there too. The form is a full-screen
  offcanvas with two columns: title and content left (`col-lg-8`), cards right (`col-lg-4`, no headings): status;
  `in_menu` + `menu_position`; slug + description. Buttons are in the `offcanvas-actions` bar of compostrap (the cards are `card border-0 bg-body-tertiary`, without a shadow). Nothing is hidden in
  tabs or accordions, so a field with an error stays visible.

## Permissions
`BaseControl` uses `AccessCheck`; grid actions `setVisible($this->isAllowed(...))`,
`addButton: $control->isAllowed('add')` of `@datagrid-heading.latte` (its button calls `add!`). Privileges of
`Backend:Page` (attributes of drago-ex/permission): `default` (the page); `add` (`handleAdd`, `#[Add]`); `edit`
(`handleEdit`, `#[Edit]`, the Edit of the row menu); `delete` (`#[Delete]`: dialog, form, the Delete of the row menu
and of the bar); `publish` (`#[Privilege('publish')]`, the menu of the status badge in the grid, `setState()` of
drago-ex/datagrid, both ways); `export` (CSV). `openModal`, `preview` and the submit of the form need only the page
(`#[View]`). project-permission reads the privileges from the code.

One form adds and edits a page, as Nette recommends (best-practices/creating-editing-form): `PageControl` has
`#[Persistent] public ?int $id` (no hidden `id` field); `handleAdd()` sets it to null, `handleEdit()` sets it before
the form is created and fills the defaults; `createComponentPage()` builds the fields and attaches `addSucceeded()`
or `editSucceeded()` by the id. Each starts with `requireAllowed()` of `AccessCheck` (403), `editSucceeded()` also
loads the page of the id (`error()` for a missing one, the URL can be forged) and keeps its status without
`publish`; `savePage()` sets the id back to null, so the following links add again.

Every grid has inline filters and no row click that opens the form: a row has a menu of three dots (row actions of drago-ex/datagrid, `addActionEdit()` and `addActionDelete()`, the latter calls `handleDelete([$id])`), the bar under the table has the bulk actions (Export, Delete), a click anywhere on a row chooses it (`setRowClickAction('select')`), states are badges that are only read (`setBadges()`). The name of a row or bulk action is its privilege, and the control has a `handle<Name>()` method the callback calls, so `PrivilegeCatalog` finds the privilege; `export` comes from `DataGrid::handleExport()`. `BaseControl::handleDelete(array $ids)` opens one confirmation for all chosen items (`$deleteTitles`, the hidden field `ids` of the delete form) and `deleteItem()` runs for each. The state (published or draft, `handlePublish(int $id, bool $publish)`) is changed in its column by the menu of its badge (`setState()`), not by a bulk action. The grid has the columns Title, Updated at (date range filter) and Status last; the slug is only in the form.

## Commands
```bash
composer phpstan
composer tester     # PageRouter with PageSlugs; the repository is an anonymous subclass on a lazy Dibi connection
```
