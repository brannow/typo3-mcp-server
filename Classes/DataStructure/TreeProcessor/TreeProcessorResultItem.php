<?php declare(strict_types=1);

namespace Hn\McpServer\DataStructure\TreeProcessor;

use Closure;

class TreeProcessorResultItem implements TreeProcessorResultItemInterface
{
    /**
     * @var mixed
     */
    private mixed $data = null;
    /**
     * [objectId]
     * @var array<int, TreeProcessorResultItemInterface> - Using object IDs for O(1) lookups
     */
    private array $children = [];
    /**
     * @var array<int, TreeProcessorResultItemInterface> - Direct mapping: languageId => item
     */
    private array $languageReference = [];
    /**
     * @var null|TreeProcessorResultItemInterface
     */
    private ?TreeProcessorResultItemInterface $parent = null;
    private ?TreeProcessorResultItemInterface $languageBase = null;
    private ?int $languageId = null;

    /**
     * Shadow items are placeholders created when processing flat data where a child
     * references a parent that hasn't been encountered yet. Once setData() is called,
     * the item is populated and no longer considered a shadow.
     */
    private bool $shadow = true;

    /**
     * @param int $primaryId
     */
    public function __construct(
        private readonly int $primaryId
    ){}

    public function __serialize(): array
    {
        return [
            'pk' => $this->primaryId,
            'lk' => $this->languageId,
            'd' => $this->data,
            'c' => $this->children,
            'lr' => $this->languageReference,
            'p' => $this->parent,
            'lb' => $this->languageBase,
        ];
    }

    public function __unserialize(array $data): void
    {
        $this->data = $data['d'];
        $this->children = $data['c'];
        $this->languageReference = $data['lr'];
        $this->parent = $data['p'];
        $this->languageBase = $data['lb'];
        $this->primaryId = $data['pk'];
        $this->languageId = $data['lk'];
        $this->shadow = false;
    }

    /**
     * Indicates whether this item is a placeholder (shadow) that hasn't received actual data yet.
     *
     * Shadow items are created when processing flat data where a child record references a parent
     * that hasn't been processed yet. The shadow acts as a placeholder until the actual parent
     * data is encountered. Once setData() is called, the item is no longer a shadow.
     *
     * Unserialized objects are always NOT shadow since they represent persisted, valid data.
     *
     * @internal
     * @return bool True if this item is still a placeholder without data
     */
    public function isShadow(): bool
    {
        return $this->shadow;
    }

    /**
     * @param mixed $data
     */
    public function setData(mixed $data): void
    {
        $this->shadow = false;
        $this->data = $data;
    }

    /**
     * @return mixed
     */
    public function getData(): mixed
    {
        return $this->data;
    }

    /**
     * @return int
     */
    public function getPrimaryId(): int
    {
        return $this->primaryId;
    }

    /**
     * @return int|null
     */
    public function getLanguageId(): ?int
    {
        return $this->languageId;
    }

    /**
     * @param int|null $languageId
     * @return TreeProcessorResultItemInterface
     */
    public function setLanguageId(?int $languageId): TreeProcessorResultItemInterface
    {
        $this->languageId = $languageId;
        $this->addLanguageReference($this, $languageId);
        return $this;
    }

    /**
     * @param TreeProcessorResultItemInterface ...$children
     */
    public function addChild(TreeProcessorResultItemInterface ...$children): void
    {
        foreach ($children as $child) {
            $uid = $child->getPrimaryId();
            // O(1) duplicate check using object ID as key
            if (!isset($this->children[$uid])) {
                $this->children[$uid] = $child;
                $child->setParentInternal($this);
            }
        }
    }

    public function addLanguageReference(TreeProcessorResultItemInterface $reference, int $languageId): void
    {
        if (!isset($this->languageReference[$languageId])) {
            $this->languageReference[$languageId] = $reference;
            if ($reference !== $this) {
                $reference->setLanguageBaseInternal($this);
            }
        }
    }

    /**
     * @return iterable<TreeProcessorResultItemInterface>
     */
    public function getChildren(): iterable
    {
        foreach ($this->children as $child) {
            yield $child;
        }
    }

    /**
     * Internal method to set parent without triggering addChild
     * @param TreeProcessorResultItemInterface|null $parent
     */
    private function setParentInternal(?TreeProcessorResultItemInterface $parent): void
    {
        $this->parent = $parent;
    }

    /**
     * Internal method to set parent without triggering addChild
     * @param TreeProcessorResultItemInterface|null $base
     */
    private function setLanguageBaseInternal(?TreeProcessorResultItemInterface $base): void
    {
        $this->languageBase = $base;
    }

    /**
     * @return TreeProcessorResultItemInterface|null
     */
    public function getParent(): ?TreeProcessorResultItemInterface
    {
        return $this->parent;
    }

    /**
     * Simple O(depth) root traversal - optimal for small trees (500 items, 2-4 levels)
     * @return TreeProcessorResultItemInterface
     */
    public function getRoot(): TreeProcessorResultItemInterface
    {
        // we use iteration to avoid function jumps (recursion) that are slower and can cause stack overflow
        $current = $this;
        while ($current->parent !== null) {
            $current = $current->parent;
        }
        return $current;
    }

    /**
     * Get translation for specific language ID
     * @param int $languageId
     * @return TreeProcessorResultItemInterface|null
     */
    public function getTranslation(int $languageId): ?TreeProcessorResultItemInterface
    {
        return $this->languageBase?->getTranslation($languageId) ?? $this->languageReference[$languageId] ?? null;
    }

    /**
     * Get all available translations as [languageId => TreeProcessorResultItemInterface]
     * @return array<int, TreeProcessorResultItemInterface>
     */
    public function getAllTranslations(): array
    {
        return $this->languageBase?->getAllTranslations() ?? $this->languageReference;
    }

    /**
     * Check if translation exists for language ID
     * @param int $languageId
     * @return bool
     */
    public function hasTranslation(int $languageId): bool
    {
        return $this->languageBase?->hasTranslation($languageId) ?? isset($this->languageReference[$languageId]);
    }

    /**
     * Get all available language IDs
     * @return int[]
     */
    public function getAvailableLanguageIds(): array
    {
        return $this->languageBase?->getAvailableLanguageIds() ?? array_keys($this->languageReference);
    }

    /**
     * Get the base translation item (language 0 equivalent)
     * Returns self if already base, otherwise returns the base item
     * @return TreeProcessorResultItemInterface
     */
    public function getBaseTranslation(): TreeProcessorResultItemInterface
    {
        return $this->languageBase ?? $this;
    }

    /**
     * @param Closure $callable
     * @param mixed ...$args
     * @return mixed
     */
    public function processCallable(Closure $callable, mixed ...$args): mixed
    {
        return $callable($this, ...$args);
    }
}
