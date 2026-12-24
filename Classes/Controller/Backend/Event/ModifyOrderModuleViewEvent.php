<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller\Backend\Event;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Own information in the module Shop › Orders, without overriding its templates: extra columns in the list
 * (e.g. the transfer state to an ERP) and extra panels on the order page (state, error text, a "send again" button
 * posting to an own backend route). The HTML is inserted as it is – escape what you put in.
 */
final class ModifyOrderModuleViewEvent
{
    /** @var list<array{label: string, cells: array<int, string>}> */
    private array $columns = [];
    /** @var list<array{title: string, html: string}> */
    private array $panels = [];

    /**
     * @param 'list'|'show' $view
     * @param list<array<string, mixed>> $orders the order rows shown (list: the current page, show: the one order)
     */
    public function __construct(
        public readonly string $view,
        public readonly array $orders,
        public readonly int $folder,
        public readonly ServerRequestInterface $request,
    ) {}

    /** @param array<int, string> $cells order uid => cell HTML */
    public function addColumn(string $label, array $cells): void
    {
        $this->columns[] = ['label' => $label, 'cells' => $cells];
    }

    public function addPanel(string $title, string $html): void
    {
        $this->panels[] = ['title' => $title, 'html' => $html];
    }

    /** @return list<array{label: string, cells: array<int, string>}> */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /** @return list<array{title: string, html: string}> */
    public function getPanels(): array
    {
        return $this->panels;
    }
}
