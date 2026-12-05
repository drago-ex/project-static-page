<?php declare(strict_types=1);

namespace App\Presentation\Backend\Page\Component\Page;

use App\Model\Page\PageEntity;
use App\Model\Page\PageMenu;
use App\Model\Page\PageRepository;
use App\Model\Page\PageSlugs;
use App\Presentation\Backend\Page\Component\BaseControl;
use App\Presentation\Backend\Page\Component\Factory;
use Dibi\Exception;
use Drago\Application\UI\Alert;
use Drago\Datagrid\DataGrid;
use Drago\Datagrid\Exception\InvalidColumnException;
use Drago\Datagrid\Exception\InvalidConfigurationException;
use Drago\Form\Autocomplete;
use Drago\Permission\Add;
use Drago\Permission\Edit;
use Drago\Permission\Privilege;
use Drago\Permission\View;
use Drago\Texy\TexyToolbar;
use Nette\Application\Attributes\Persistent;
use Nette\Application\Attributes\Requires;
use Nette\Application\BadRequestException;
use Nette\Application\ForbiddenRequestException;
use Nette\Application\InvalidPresenterException;
use Nette\Application\IPresenterFactory;
use Nette\Application\UI\Form;
use Nette\Application\UI\InvalidLinkException;
use Nette\Forms\Controls\BaseControl as BaseInput;
use Nette\Http\IRequest;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Nette\Routing\Router;
use function is_string;


/**
 * One form adds and edits a page, as Nette recommends (best-practices/creating-editing-form): the id of the edited page
 * is persistent, so the submit knows it, and the factory attaches addSucceeded() or editSucceeded() by it.
 */
class PageControl extends BaseControl
{
	/** The page being edited, null while adding. */
	#[Persistent]
	public ?int $id = null;


	public function __construct(
		public Factory $factory,
		private readonly PageRepository $pageRepository,
		private readonly PageSlugs $pageSlugs,
		private readonly PageMenu $pageMenu,
		private readonly Router $router,
		private readonly IPresenterFactory $presenterFactory,
		private readonly IRequest $httpRequest,
		private readonly TexyToolbar $texyToolbar,
	) {
		parent::__construct($this->factory);
	}


	public function render(): void
	{
		$template = $this->createRender();
		$template->setFile(__DIR__ . '/page.latte');
		$template->render();
	}


	/** Opens the empty form for a new page. */
	#[Add]
	#[Requires(ajax: true)]
	public function handleAdd(): void
	{
		$this->id = null;
		$this->redrawOffCanvas();
	}


	/**
	 * Opens the form with the page; the id is set before the form is created, so it gets editSucceeded().
	 * @throws Exception
	 * @throws BadRequestException
	 */
	#[Edit]
	#[Requires(ajax: true)]
	public function handleEdit(int $id): void
	{
		$item = $this->pageRepository->table->get($id)->record();
		if ($item === null) {
			$this->error();
		}

		$this->id = $id;
		$form = $this->getComponent('page');
		$form->setDefaults((array) $item);

		$sendControl = $this->getFormComponent($form, 'send');
		$sendControl?->setCaption('Edit page');

		$this->redrawOffCanvas();
	}


	/**
	 * Publishes a page or takes it back to a draft (the menu of the state in the grid).
	 * @throws Exception
	 * @throws InvalidLinkException
	 */
	#[Privilege('publish')]
	#[Requires(methods: 'POST', ajax: true)]
	public function handlePublish(int $id, bool $publish = true): void
	{
		$this->pageRepository->table->update([PageEntity::ColumnStatus => $publish ? PageEntity::StatusPublished : PageEntity::StatusDraft])
			->where('%n = ?', PageEntity::PrimaryKey, $id)
			->execute();

		$this->pageSlugs->clean();
		$this->pageMenu->clean();
		$this->addFlashMessage(
			$publish ? 'The page has been published.' : 'The page has been taken back to a draft.',
			Alert::Success,
		);
		$this->addRedraw($this->snippetMessage);
		$this['dataGrid']->redrawDataGrid();
	}


	/** Returns the HTML of the content for the preview of the Texy toolbar; it only reads, the page is enough. */
	#[View]
	#[Requires(methods: 'POST', ajax: true)]
	public function handlePreview(): void
	{
		$this->getPresenter()->sendJson($this->texyToolbar->getPreview());
	}


	/**
	 * @throws InvalidColumnException
	 * @throws InvalidConfigurationException
	 */
	protected function createComponentDataGrid(): DataGrid
	{
		$grid = new DataGrid;
		$grid->setTranslator($this->translator);
		$grid->setFilterMode('inline');
		$grid->setDataSource($this->pageRepository->getPagesFluent())
			->setPrimaryKey(PageEntity::PrimaryKey);

		$grid->addColumnText(PageEntity::ColumnTitle, 'Title')
			->setFilterText();

		$grid->addColumnDate(PageEntity::ColumnUpdatedAt, 'Updated at', format: 'j. n. Y H:i')
			->setFilterDate(range: true);

		// the status is last, as in every grid: a badge with a menu of the states, only read without the privilege
		$grid->addColumnText(PageEntity::ColumnStatus, 'Status')
			->setState(
				'publish',
				fn(int $id, int|string $status) => $this->handlePublish($id, $status === PageEntity::StatusPublished),
				[
					PageEntity::StatusPublished => ['Published', 'success'],
					PageEntity::StatusDraft => ['Draft', 'secondary'],
				],
				enabled: $this->isAllowed('publish'),
			)
			->setFilterSelect([
				PageEntity::StatusDraft => 'Draft',
				PageEntity::StatusPublished => 'Published',
			]);

		// A row has a menu of three dots with Edit and Delete of that row; the bar under the table works with the rows
		// chosen by their checkboxes or by a click anywhere on a row.
		$grid->addActionEdit(fn(int $id) => $this->handleEdit($id))
			->setVisible($this->isAllowed('edit'));
		$grid->addActionDelete(fn(int $id) => $this->handleDelete([$id]))
			->setVisible($this->isAllowed('delete'));
		$grid->setRowClickAction('select');
		$grid->addBulkActionExport()
			->setVisible($this->isAllowed('export'));
		$grid->addBulkActionDelete(fn(array $ids) => $this->handleDelete($ids))
			->setVisible($this->isAllowed('delete'));

		// "Export" under the table: all rows of the current filters
		$grid->setExport('pages.csv', button: $this->isAllowed('export'));

		return $grid;
	}


	/**
	 * The form of a page; its submit needs only the page, addSucceeded() and editSucceeded() check their privilege.
	 * @throws InvalidLinkException
	 */
	#[View]
	protected function createComponentPage(): Form
	{
		$form = $this->factory->create();
		$form->addTextInput(PageValues::Title, 'Title')
			->setAutocomplete(Autocomplete::Off)
			->setRequired('Please enter title.')
			->addRule($form::MaxLength, 'The title can have at most %d characters.', PageEntity::ColumnTitleSize);

		$form->addSlugInput(PageValues::Slug, 'Slug')
			->setRequired('Please enter slug.');

		$form->addTextInput(PageValues::Description, 'Description for search engines')
			->setAutocomplete(Autocomplete::Off)
			->setNullable()
			->addRule($form::MaxLength, 'The description can have at most %d characters.', PageEntity::ColumnDescriptionSize);

		$form->addTextAreaInput(PageValues::Content, 'Content (Texy)')
			->setHtmlAttribute('data-texy-toolbar', $this->texyToolbar->getOptions($this->link('preview!')));

		$form->addSelect(PageValues::Status, 'Status', [
			PageEntity::StatusDraft => 'Draft',
			PageEntity::StatusPublished => 'Published',
		])
			->setDefaultValue(PageEntity::StatusDraft)
			->setRequired('Please select status.')
			// without the privilege publish the status is only shown; processPageForm() keeps it
			->setDisabled(!$this->isAllowed('publish'));

		$form->addCheckbox(PageValues::InMenu, 'Show in the menu');

		$form->addIntegerInput(PageValues::MenuPosition, 'Position in the menu')
			->setDefaultValue(0)
			->setRequired('Please enter the position in the menu.')
			// the column is INT, a larger number would fail only in the database
			->addRule($form::Range, 'The position in the menu must be from %d to %d.', [0, 2_147_483_647]);

		$form->addSubmit('send', 'Send');
		$form->onValidate[] = $this->validatePageForm(...);
		$form->onSuccess[] = $this->id === null ? $this->addSucceeded(...) : $this->editSucceeded(...);
		// errors found on the server (a reserved slug, those added by savePage()) are shown in the open offcanvas
		$form->onError[] = fn() => $this->redrawOffCanvas();
		return $form;
	}


	/** @throws Exception */
	protected function deleteItem(int $id): void
	{
		$this->pageRepository->table
			->delete(PageEntity::PrimaryKey, $id)
			->execute();

		$this->pageSlugs->clean();
		$this->pageMenu->clean();
	}


	/** @throws Exception */
	protected function getItemTitle(int $id): ?string
	{
		return $this->pageRepository->table
			->get($id)
			->record()
			?->title;
	}


	/** Pages live at the top level (/slug), so a slug must not take the address of another presenter. */
	private function validatePageForm(Form $form, PageValues $values): void
	{
		$input = $form->getComponent(PageValues::Slug);
		if ($input instanceof BaseInput && $this->isReservedSlug($values->slug)) {
			$input->addError('This address is already used by another part of the site.');
		}
	}


	/** True when /slug already leads to an existing presenter, e.g. /admin, /sign or /en. */
	private function isReservedSlug(string $slug): bool
	{
		$url = $this->httpRequest->getUrl();
		$params = $this->router->match(new Request(new UrlScript($url->getBaseUrl() . $slug, $url->getBasePath())));
		$presenter = $params['presenter'] ?? null;
		if (!is_string($presenter) || $presenter === 'Front:Page') {
			return false;
		}

		try {
			$this->presenterFactory->getPresenterClass($presenter);
			return true;
		} catch (InvalidPresenterException) {
			return false;
		}
	}


	/**
	 * Inserts a new page; without the privilege publish it is a draft.
	 * @throws ForbiddenRequestException
	 */
	private function addSucceeded(Form $form, PageValues $values): void
	{
		$this->requireAllowed('add');
		if (!$this->isAllowed('publish')) {
			$values->status = PageEntity::StatusDraft;
		}

		$this->savePage($form, $values, 'Insert successful.');
	}


	/**
	 * Updates the page of the persistent id, which must exist (a URL can be forged); without the privilege publish it
	 * keeps its status.
	 * @throws Exception
	 * @throws BadRequestException
	 */
	private function editSucceeded(Form $form, PageValues $values): void
	{
		$this->requireAllowed('edit');
		$page = $this->pageRepository->table->get((int) $this->id)->record();
		if ($page === null) {
			$this->error();
		}

		if (!$this->isAllowed('publish')) {
			$values->status = $page->status;
		}

		$values->id = $page->id;
		$this->savePage($form, $values, 'Update successful.');
	}


	/** Saves the page, then closes the form and leaves the edit (the id), so the next links add again. */
	private function savePage(Form $form, PageValues $values, string $message): void
	{
		try {
			$this->pageRepository->table->save($values);
			$this->pageSlugs->clean();
			$this->pageMenu->clean();
			$this->addFlashMessage($message, Alert::Success);
			$this->addRedraw($this->snippetMessage);

			$this->id = null;
			$form->reset();
			$this->closeDialogs();
			$this['dataGrid']->redrawDataGrid();

		} catch (\Throwable $e) {
			// shown in the open offcanvas by onError
			$form->addError(match ($e->getCode()) {
				1062 => 'This page already exists.',
				default => $this->logUnexpected($e),
			});
		}
	}
}
