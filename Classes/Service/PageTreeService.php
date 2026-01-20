<?php declare(strict_types=1);

namespace Hn\McpServer\Service;

use Hn\McpServer\DataStructure\TreeProcessor\TreeProcessorArrayData;
use Hn\McpServer\DataStructure\TreeProcessor\TreeProcessorResultInterface;
use Hn\McpServer\DataStructure\TreeProcessor\TreeProcessorResultItemInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Service for retrieving and processing the TYPO3 page tree
 *
 * Uses a single query approach with TreeProcessor for efficient tree building.
 */
class PageTreeService
{
    private const TABLE_PAGES = 'pages';
    private const FIELD_UID = 'uid';
    private const FIELD_PID = 'pid';
    private const FIELD_LANGUAGE = 'sys_language_uid';
    private const FIELD_LANGUAGE_PARENT = 'l10n_parent';

    private ?TreeProcessorResultInterface $cachedTree = null;

    public function __construct(
        private readonly ConnectionPool $connectionPool
    ) {}

    /**
     * Get the complete page tree
     *
     * @param bool $refresh Force refresh of cached tree
     * @return TreeProcessorResultInterface
     */
    public function getPageTree(bool $refresh = false): TreeProcessorResultInterface
    {
        if ($this->cachedTree !== null && !$refresh) {
            return $this->cachedTree;
        }

        $pageData = $this->fetchAllPages();

        $this->cachedTree = (new TreeProcessorArrayData(
            primaryKey: self::FIELD_UID,
            relationKey: self::FIELD_PID,
            languageKey: self::FIELD_LANGUAGE,
            languageRelationKey: self::FIELD_LANGUAGE_PARENT,
            data: $pageData
        ))->getResult();

        return $this->cachedTree;
    }

    /**
     * Get root items filtered by language
     *
     * @param int|null $languageId Language ID to filter (0 = default language, null = all)
     * @return TreeProcessorResultItemInterface[]
     */
    public function getRootItems(?int $languageId = 0): array
    {
        return $this->getPageTree()->getRootItems($languageId);
    }

    /**
     * Get a specific page item by UID
     *
     * @param int $pageUid
     * @return TreeProcessorResultItemInterface|null
     */
    public function getPageItem(int $pageUid): ?TreeProcessorResultItemInterface
    {
        return $this->getPageTree()->getItem($pageUid);
    }

    /**
     * Fetch all pages from database in a single query
     *
     * @return array
     */
    private function fetchAllPages(): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE_PAGES);

        // Only apply DeletedRestriction - we want hidden/timed pages in the tree
        $queryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class));

        return $queryBuilder
            ->select('*')
            ->from(self::TABLE_PAGES)
            ->orderBy('pid')
            ->addOrderBy('sorting')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Collect all page UIDs from a subtree starting at given item
     *
     * @param TreeProcessorResultItemInterface $startItem
     * @param int|null $maxDepth Maximum depth to traverse (null = unlimited)
     * @return int[]
     */
    public function collectPageUids(TreeProcessorResultItemInterface $startItem, ?int $maxDepth = null): array
    {
        $uids = [$startItem->getPrimaryId()];

        if ($maxDepth === null || $maxDepth > 0) {
            $nextDepth = $maxDepth !== null ? $maxDepth - 1 : null;
            foreach ($startItem->getChildren() as $child) {
                $uids = array_merge($uids, $this->collectPageUids($child, $nextDepth));
            }
        }

        return $uids;
    }

    /**
     * Collect UIDs from multiple root items
     *
     * @param TreeProcessorResultItemInterface[] $items
     * @param int|null $maxDepth
     * @return int[]
     */
    public function collectPageUidsFromItems(array $items, ?int $maxDepth = null): array
    {
        $uids = [];
        foreach ($items as $item) {
            $uids = array_merge($uids, $this->collectPageUids($item, $maxDepth));
        }
        return array_unique($uids);
    }
}
