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
use Drago\Permission\Access;
use Drago\Texy\TexyToolbar;
use Nette\Application\Attributes\Requires;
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


class PageControl extends BaseControl
{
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


	/**
	 * Handles page edit.
	 * @throws Exception
	 */
	#[Requires(ajax: true)]
	public function handleEdit(int $id): void
	{
		$item = $this->pageRepository->table->get($id)->record();
		if ($item === null) {
			$this->error();
		}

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
	#[Access]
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


	/** @throws InvalidLinkException */
	#[Access('edit')]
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

		$form->addHidden('id')
			->setNullable()
			->addRule($form::Integer);

		$form->addSubmit('send', 'Send');
		$form->onValidate[] = $this->validatePageForm(...);
		$form->onSuccess[] = $this->processPageForm(...);
		// errors found on the server (a reserved slug, those added by processPageForm()) are shown in the open offcanvas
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


	/** @throws Exception */
	private function processPageForm(Form $form, PageValues $values): void
	{
		// without the privilege publish a new page is a draft and an edited one keeps its status
		if (!$this->isAllowed('publish')) {
			$values->status = (int) $values->id > 0
				? $this->pageRepository->table->get((int) $values->id)->record()->status ?? PageEntity::StatusDraft
				: PageEntity::StatusDraft;
		}

		try {
			$message = (int) $values->id > 0 ? 'Update successful.' : 'Insert successful.';

			$this->pageRepository->table->save($values);
			$this->pageSlugs->clean();
			$this->pageMenu->clean();
			$this->addFlashMessage($message, Alert::Success);
			$this->addRedraw($this->snippetMessage);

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
