<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * A folder cycle in the stored data (CycleA's parent is CycleB and CycleB's parent is CycleA)
 * must not hang the page. Neither folder is top-level, so the cycle is never drawn in the tree.
 * It is only reached through the stored view (restoreView -> ancestorsOf) or a folder delete
 * (descendantFolderIds), and both used to loop forever.
 */
final class FolderCycleDataUiTest extends UiTestCase
{
    /** @return array{0: Folder, 1: Folder} */
    private function makeCycle(): array
    {
        $a = Folder::create(owner: $this->user, name: 'CycleA');
        $b = Folder::create(owner: $this->user, name: 'CycleB');
        $a->setParent($b);
        $a->save();
        $b->setParent($a);
        $b->save();
        return [$a, $b];
    }

    public function testStoredViewSelectingACycleFolderDoesNotHangThePage(): void
    {
        [$a] = $this->makeCycle();
        Folder::create(owner: $this->user, name: 'Normal');
        $this->openApp();
        $view = [
            'expanded' => [],
            'selection' => [['type' => 'folder', 'id' => $a->id]],
            'anchor' => ['type' => 'folder', 'id' => $a->id],
            'note' => null,
        ];
        $this->page->evaluate(
            '([key, value]) => sessionStorage.setItem(key, value)',
            ["notebook:{$this->user->id}:ui", json_encode($view)],
        );
        // waitUntil 'commit': a hung page must not make the reload itself block until its timeout.
        $this->page->reload(['waitUntil' => 'commit']);
        $this->row('Normal')->waitFor();
        $this->assertSame(2, $this->page->evaluate('() => 1 + 1'));
    }

    public function testDeletingANormalFolderStillWorksWhenTheDataHasACycle(): void
    {
        $this->makeCycle();
        $normal = Folder::create(owner: $this->user, name: 'Normal');
        Note::create(owner: $this->user, title: 'Inside', folder: $normal);
        $this->openApp();
        $this->row('Normal')->click();
        $this->page->click('#btn-delete');
        $this->row('Normal')->waitFor(['state' => 'detached']);
        $this->assertSame(0, Folder::count(name: 'Normal', deleted_at: null));
        $this->assertSame(1, Folder::count(name: 'Normal', binned: true));
        $this->assertSame(2, $this->page->evaluate('() => 1 + 1'));

        $this->page->click('#btn-new-note');
        $this->row('Untitled')->waitFor();
    }
}
