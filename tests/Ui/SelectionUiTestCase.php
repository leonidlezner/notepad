<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

abstract class SelectionUiTestCase extends UiTestCase
{
    /** @return list<string> */
    protected function selectedNames(): array
    {
        return $this->page->evaluate(
            "() => [...document.querySelectorAll('#tree .row.selected .label')].map(e => e.textContent)"
        );
    }

    /** @return list<string> */
    protected function sortedSelectedNames(): array
    {
        $names = $this->selectedNames();
        sort($names);
        return $names;
    }

    protected function ctrlClick(string $text): void
    {
        $this->row($text)->click(['modifiers' => [self::mod()]]);
    }

    protected function shiftClick(string $text, bool $ctrl = false): void
    {
        $this->row($text)->click(['modifiers' => $ctrl ? ['Shift', self::mod()] : ['Shift']]);
    }
}
