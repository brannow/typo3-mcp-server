<?php declare(strict_types=1);

namespace Hn\McpServer\DataStructure\TreeProcessor;

use Generator;

interface TreeProcessorResultInterface
{
    /**
     * @param int|null $languageId Filter by language ID (null = all languages)
     * @return TreeProcessorResultItemInterface[]
     */
    public function getRootItems(?int $languageId = null): array;

    /**
     * Generator version for memory-efficient iteration over root items
     * @param int|null $languageId Filter by language ID (null = all languages)
     * @return Generator<TreeProcessorResultItemInterface>
     */
    public function getRootItemsGenerator(?int $languageId = null): Generator;

    /**
     * @param int $id
     * @return TreeProcessorResultItemInterface|null
     */
    public function getItem(int $id): ?TreeProcessorResultItemInterface;

    /**
     * get All items with the primary id as key
     * @return Generator<int, TreeProcessorResultItemInterface>
     */
    public function getItems(?int $languageId = null): Generator;

    /**
     * @return int
     */
    public function count(): int;

    /**
     * detects Overlay system = false, or Multi Tree Single language systems = true (default: false)
     *
     * @return bool
     */
    public function isMultiTreeLanguageSetup(): bool;
}
