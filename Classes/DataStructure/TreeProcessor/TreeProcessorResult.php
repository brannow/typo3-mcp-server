<?php declare(strict_types=1);

namespace Hn\McpServer\DataStructure\TreeProcessor;

use Generator;

class TreeProcessorResult implements TreeProcessorGeneratorInterface
{
    private string|int|null $primaryKey = null;
    private string|int|null $relationKey = null;
    private string|int|null $languageKey = null;
    private string|int|null $languageRelationKey = null;
    /**
     * @var array<int, TreeProcessorResultItemInterface>
     */
    private array $list = [];

    /**
     * @var array<int, TreeProcessorResultItemInterface> - O(1) root item tracking
     */
    private array $rootItems = [];

    public function __serialize(): array
    {
        return [
            'c' => [
                'p' => $this->primaryKey,
                'r' => $this->relationKey,
                'l' => $this->languageKey,
                'lr' => $this->languageRelationKey
            ],
            'r' => $this->rootItems,
            'l' => $this->list,
        ];
    }

    public function __unserialize(array $data): void
    {
        $this->rootItems = $data['r'];
        $this->list = $data['l'];
        $this->primaryKey = $data['c']['p'];
        $this->relationKey = $data['c']['r'];
        $this->languageKey = $data['c']['l'];
        $this->languageRelationKey = $data['c']['lr'];
    }

    /**
     * @internal
     * @param int|string|null $primaryKey
     * @return TreeProcessorGeneratorInterface
     */
    public function setPrimaryKey(int|string|null $primaryKey): TreeProcessorGeneratorInterface
    {
        $this->primaryKey = $primaryKey;
        return $this;
    }

    /**
     * @internal
     * @param int|string|null $relationKey
     * @return TreeProcessorGeneratorInterface
     */
    public function setRelationKey(int|string|null $relationKey): TreeProcessorGeneratorInterface
    {
        $this->relationKey = $relationKey;
        return $this;
    }

    /**
     * @internal
     * @param int|string|null $languageKey
     * @return TreeProcessorGeneratorInterface
     */
    public function setLanguageKey(int|string|null $languageKey): TreeProcessorGeneratorInterface
    {
        $this->languageKey = $languageKey;
        return $this;
    }

    /**
     * @internal
     * @param int|string|null $languageRelationKey
     * @return TreeProcessorGeneratorInterface
     */
    public function setLanguageRelationKey(int|string|null $languageRelationKey): TreeProcessorGeneratorInterface
    {
        $this->languageRelationKey = $languageRelationKey;
        return $this;
    }

    /**
     * @param int|null $languageId Filter by language ID (null = all languages)
     * @return TreeProcessorResultItemInterface[]
     */
    public function getRootItems(?int $languageId = null): array
    {
        if ($languageId === null) {
            return array_values($this->rootItems);
        }

        return array_values(array_filter(
            $this->rootItems,
            fn(TreeProcessorResultItemInterface $item) => $item->getLanguageId() === $languageId
        ));
    }

    /**
     * Generator version for memory-efficient iteration over root items
     * @param int|null $languageId Filter by language ID (null = all languages)
     * @return Generator<TreeProcessorResultItemInterface>
     */
    public function getRootItemsGenerator(?int $languageId = null): Generator
    {
        foreach ($this->rootItems as $item) {
            if ($languageId === null || $item->getLanguageId() === $languageId) {
                yield $item;
            }
        }
    }

    /**
     * @param int $primaryId
     * @return TreeProcessorResultItemInterface
     * @internal
     */
    protected function getNewItemObject(int $primaryId): TreeProcessorResultItemInterface
    {
        return new TreeProcessorResultItem(primaryId: $primaryId);
    }

    /**
     * @param int $id
     * @param bool $createIfNotExists
     * @return TreeProcessorResultItemInterface|null
     */
    public function getItem(int $id, bool $createIfNotExists = false): ?TreeProcessorResultItemInterface
    {
        if ($createIfNotExists) {
            return $this->list[$id] ??= $this->getNewItemObject($id);
        }

        return $this->list[$id] ?? null;
    }

    /**
     * @return int
     */
    public function count(): int
    {
        return count($this->list);
    }

    /**
     * @return Generator<int, TreeProcessorResultItemInterface>
     */
    public function getItems(?int $languageId = null): Generator
    {
        foreach ($this->list as $id => $item) {
            if ($languageId === null || $item->getLanguageId() === $languageId) {
                yield $id => $item;
            }
        }
    }

    /**
     * @internal
     * @param TreeProcessorDataInterface $data
     * @param mixed $item
     */
    public function processData(TreeProcessorDataInterface $data, mixed $item): void
    {
        $id = $data->getPrimaryIdFromData($item);
        if ($id <= 0) {
            return;
        }

        $langId = $data->getLanguageIdFromData($item);
        $langRefId = $data->getLanguageRelationIdFromData($item);

        if ($langRefId > 0) {
            // Translation overlay: attach to base item only, not in $list or tree structure
            $itemObj = $this->getNewItemObject($id);
            $itemObj->setLanguageId($langId);
            $itemObj->setData($item);

            $baseItem = $this->getItem($langRefId, true);
            $baseItem->addLanguageReference($itemObj, $langId);
        } else {
            // Standalone item: add to $list and tree structure
            $itemObj = $this->setItemData($id, $langId, $data, $item);
            $rid = $data->getRelationIdFromData($item);

            if ($rid > 0) {
                $parentItem = $this->getItem($rid, true);
                $parentItem->addChild($itemObj);
                unset($this->rootItems[$id]);
            } else {
                $this->rootItems[$id] = $itemObj;
            }
        }
    }

    /**
     * detects Overlay system = false, or Multi Tree Single language systems = true (default: false)
     *
     * @return bool
     */
    public function isMultiTreeLanguageSetup(): bool
    {
        if ($this->languageKey === null || $this->languageRelationKey === null) {
            return false;
        }

        foreach ($this->rootItems as $item) {
            $data = $item->getData();
            $langId = $data[$this->languageKey] ?? null;
            $langRefId = $data[$this->languageRelationKey] ?? null;
            if ($langId > 0 && $langRefId === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param int $id
     * @param int $languageId
     * @param TreeProcessorDataInterface $data
     * @param mixed $item
     * @return TreeProcessorResultItemInterface
     * @internal
     */
    protected function setItemData(int $id, int $languageId, TreeProcessorDataInterface $data, mixed $item): TreeProcessorResultItemInterface
    {
        $itemObj = $this->getItem($id, true);
        if ($itemObj->isShadow()) {
            $itemObj->setLanguageId($languageId);
            $itemObj->setData($item);
        }

        return $itemObj;
    }

    /**
     * Removes all branches that have no data (shadow nodes) and their children.
     *
     * Shadow nodes are placeholders created when a child record references a parent ID
     * that doesn't exist in the dataset. This can happen with:
     * - Orphaned records (deleted parents)
     * - Filtered datasets (parent excluded by query conditions)
     * - Data integrity issues
     *
     * This cleanup ensures the tree only contains valid, populated nodes.
     *
     * @return void
     */
    public function removeDeadBranches(): void
    {
        foreach (array_filter($this->list, fn($i) => $i->isShadow()) as $zombie) {
            $this->pruneNode($zombie);
        }

        // remove rootItems that are not in the "list" anymore
        $this->rootItems = array_intersect_key(
            $this->rootItems,
            $this->list
        );
    }

    /**
     * Recursively removes a node and all its children from the tree.
     *
     * @param TreeProcessorResultItemInterface $item The node to remove
     * @return void
     */
    private function pruneNode(TreeProcessorResultItemInterface $item): void
    {
        foreach ($item->getChildren() as $child) {
            $this->pruneNode($child);
        }

        unset($this->list[$item->getPrimaryId()]);
    }
}
