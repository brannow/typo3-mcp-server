<?php declare(strict_types=1);

namespace Hn\McpServer\DataStructure\TreeProcessor;

interface TreeProcessorGeneratorInterface extends TreeProcessorResultInterface
{
    /**
     * @param TreeProcessorDataInterface $data
     * @param mixed $item
     */
    public function processData(TreeProcessorDataInterface $data, mixed $item): void;

    /**
     * @param string|int|null $primaryKey
     * @return TreeProcessorGeneratorInterface
     */
    public function setPrimaryKey(string|int|null $primaryKey): TreeProcessorGeneratorInterface;

    /**
     * @param string|int|null $relationKey
     * @return TreeProcessorGeneratorInterface
     */
    public function setRelationKey(string|int|null $relationKey): TreeProcessorGeneratorInterface;

    /**
     * @param string|int|null $languageKey
     * @return TreeProcessorGeneratorInterface
     */
    public function setLanguageKey(string|int|null $languageKey): TreeProcessorGeneratorInterface;

    /**
     * @param string|int|null $languageRelationKey
     * @return TreeProcessorGeneratorInterface
     */
    public function setLanguageRelationKey(string|int|null $languageRelationKey): TreeProcessorGeneratorInterface;

    /**
     * @param int $id
     * @param bool $createIfNotExists
     * @return TreeProcessorResultItemInterface|null
     */
    public function getItem(int $id, bool $createIfNotExists = false): ?TreeProcessorResultItemInterface;

    /**
     * Removes all branches that have no data (shadow nodes) and their children.
     * Shadow nodes are placeholders created when a child references a parent that
     * doesn't exist in the dataset. This cleanup ensures the tree only contains
     * valid, populated nodes.
     *
     * @return void
     */
    public function removeDeadBranches(): void;
}
