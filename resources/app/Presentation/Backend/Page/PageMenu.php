<?php declare(strict_types=1);

namespace App\Presentation\Backend\Page;

use Drago\UI\Backend\Menu\MenuItem;
use Drago\UI\Backend\Menu\MenuProvider;


/** The item of the static pages in the administration menu of drago-ex/drago-ui. */
final class PageMenu implements MenuProvider
{
	public function getItems(): array
	{
		return [new MenuItem('page', 'Static pages', 'Backend:Page:default', 'bi-file-earmark-text', section: 'content', order: 50)];
	}
}
