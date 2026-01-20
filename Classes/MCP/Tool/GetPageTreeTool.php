<?php

declare(strict_types=1);

namespace Hn\McpServer\MCP\Tool;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\ArrayParameterType;
use Hn\McpServer\DataStructure\TreeProcessor\TreeProcessorResultItemInterface;
use Hn\McpServer\MCP\Tool\Record\AbstractRecordTool;
use Hn\McpServer\Service\LanguageService;
use Hn\McpServer\Service\PageTreeService;
use Hn\McpServer\Service\SiteInformationService;
use Mcp\Types\CallToolResult;
use Mcp\Types\TextContent;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Tool for retrieving the TYPO3 page tree
 */
class GetPageTreeTool extends AbstractRecordTool
{
    private const DOKTYPE_LABELS_UNKNOWN = 'Unknown Type';
    private const DOKTYPE_LABELS = [
        PageRepository::DOKTYPE_DEFAULT => 'Page',
        PageRepository::DOKTYPE_LINK => 'Link',
        PageRepository::DOKTYPE_SHORTCUT => 'Shortcut',
        PageRepository::DOKTYPE_BE_USER_SECTION => 'Backend Section',
        PageRepository::DOKTYPE_MOUNTPOINT => 'Mount Point',
        PageRepository::DOKTYPE_SPACER => 'Spacer',
        PageRepository::DOKTYPE_SYSFOLDER => 'System Folder',
    ];

    public function __construct(
        private readonly SiteInformationService $siteInformationService,
        private readonly LanguageService $languageService,
        private readonly PageTreeService $pageTreeService,
        private readonly ConnectionPool $connectionPool
    ) {
        parent::__construct();
    }

    /**
     * Get the tool schema
     */
    public function getSchema(): array
    {
        $schema = [
            'description' => 'Get the TYPO3 page tree structure as a readable text tree. Essential for understanding page hierarchy before creating new pages, finding pages by their position, and verifying parent-child relationships.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'startPage' => [
                        'type' => 'integer',
                        'description' => 'The page ID to start from (0 for root, default: 0)',
                    ],
                    'depth' => [
                        'type' => 'integer',
                        'description' => 'Maximum depth of pages to display (default: unlimited). Use to limit output size.',
                    ],
                ],
                'required' => [],
            ],
        ];

        // Only add language parameter if multiple languages are configured
        $availableLanguages = $this->languageService->getAvailableIsoCodes();
        if (count($availableLanguages) > 1) {
            $schema['inputSchema']['properties']['language'] = [
                'type' => 'string',
                'description' => 'Language ISO code to show translated page titles (e.g., "de", "fr"). Shows translation status for each page.',
                'enum' => $availableLanguages,
            ];
        }

        // Add annotations
        $schema['annotations'] = [
            'readOnlyHint' => true,
            'idempotentHint' => true
        ];

        return $schema;
    }

    /**
     * Execute the tool logic
     */
    protected function doExecute(array $params): CallToolResult
    {
        $startPage = (int)($params['startPage'] ?? 0);
        $depth = isset($params['depth']) ? (int)$params['depth'] : null;
        $languageUid = null;

        // Handle language parameter if provided
        if (isset($params['language'])) {
            $languageUid = $this->languageService->getUidFromIsoCode($params['language']);
            if ($languageUid === null) {
                throw new \InvalidArgumentException('Unknown language code: ' . $params['language']);
            }
        }

        // Get the page tree using the service
        $tree = $this->pageTreeService->getPageTree();

        // Determine starting points for rendering
        if ($startPage === 0) {
            // Start from root - get all root items in default language
            $startItems = $this->pageTreeService->getRootItems(0);
        } else {
            // Start from specific page
            $startItem = $this->pageTreeService->getPageItem($startPage);
            if ($startItem === null) {
                throw new \InvalidArgumentException('Page not found: ' . $startPage);
            }
            $startItems = [$startItem];
        }

        // Collect all page UIDs that will be rendered (respecting depth)
        $pageUids = $this->pageTreeService->collectPageUidsFromItems($startItems, $depth);

        // Get record counts for all pages
        $recordCounts = $this->getRecordCounts($pageUids);

        // Get plugin hints for all pages
        $pluginHints = [];
        foreach ($pageUids as $uid) {
            $hint = $this->getPluginStorageHints($uid);
            if ($hint) {
                $pluginHints[$uid] = $hint;
            }
        }

        // Convert the page tree to a text-based tree with indentation
        $textTree = '';
        foreach ($startItems as $item) {
            $textTree .= $this->renderTextTree($item, 0, $depth, $languageUid, $recordCounts, $pluginHints);
        }

        return new CallToolResult([new TextContent($textTree)]);
    }

    /**
     * Get record counts for given page UIDs
     */
    protected function getRecordCounts(array $pageUids): array
    {
        if (empty($pageUids)) {
            return [];
        }

        $recordCounts = [];

        // Get accessible tables (exclude read-only system tables)
        $accessibleTables = $this->tableAccessService->getAccessibleTables(false);

        foreach ($accessibleTables as $table => $accessInfo) {
            // Skip pages table itself
            if ($table === 'pages') {
                continue;
            }

            $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);

            // Only apply DeletedRestriction
            $queryBuilder->getRestrictions()
                ->removeAll()
                ->add(GeneralUtility::makeInstance(DeletedRestriction::class));

            // Count records grouped by pid
            $counts = $queryBuilder
                ->select('pid')
                ->addSelectLiteral('COUNT(*) AS count')
                ->from($table)
                ->where(
                    $queryBuilder->expr()->in(
                        'pid',
                        $queryBuilder->createNamedParameter(
                            $pageUids,
                            ArrayParameterType::INTEGER
                        )
                    )
                )
                ->groupBy('pid')
                ->executeQuery()
                ->fetchAllAssociative();

            // Store counts
            foreach ($counts as $row) {
                $pid = (int)$row['pid'];
                $count = (int)$row['count'];

                if (!isset($recordCounts[$pid])) {
                    $recordCounts[$pid] = [];
                }

                $recordCounts[$pid][$table] = $count;
            }
        }

        return $recordCounts;
    }

    /**
     * Get plugin storage hints for a page
     */
    protected function getPluginStorageHints(int $pageId): string
    {
        $hints = '';

        // Query for plugins on this page
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('tt_content');

        $queryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class));

        $plugins = $queryBuilder
            ->select('*')
            ->from('tt_content')
            ->where(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pageId, ParameterType::INTEGER)),
                $queryBuilder->expr()->eq('CType', $queryBuilder->createNamedParameter('list'))
            )
            ->executeQuery()
            ->fetchAllAssociative();

        foreach ($plugins as $plugin) {
            // Check for news plugin with startingpoint configuration
            if (isset($plugin['list_type']) && $plugin['list_type'] === 'news_pi1' && !empty($plugin['pi_flexform'])) {
                // Simple regex to extract startingpoint value
                if (preg_match('/<field index="settings\.startingpoint">.*?<value[^>]*>(\d+)<\/value>/s', $plugin['pi_flexform'], $matches)) {
                    $storagePid = (int)$matches[1];
                    $hints .= ' [news plugin → pid:' . $storagePid . ']';
                }
            }
        }

        return $hints;
    }


    /**
     * Render a tree item and its children as text
     */
    protected function renderTextTree(
        TreeProcessorResultItemInterface $item,
        int $level,
        ?int $maxDepth,
        ?int $languageUid,
        array $recordCounts,
        array $pluginHints
    ): string {
        $result = '';
        $indent = str_repeat('  ', $level);
        $data = $item->getData();

        if (!is_array($data)) {
            return $result;
        }

        $pageUid = $item->getPrimaryId();
        $title = $data['nav_title'] ?: $data['title'];
        $hidden = (bool)($data['hidden'] ?? false);
        $doktype = (int)($data['doktype'] ?? PageRepository::DOKTYPE_DEFAULT);

        $hiddenMark = $hidden ? ' [HIDDEN]' : '';
        $doktypeLabel = self::DOKTYPE_LABELS[$doktype] ?? self::DOKTYPE_LABELS_UNKNOWN;

        // Start building the line: [uid] Title [Type]
        $result .= $indent . '- [' . $pageUid . '] ' . $title . ' [' . $doktypeLabel . ']' . $hiddenMark;

        // Add translation status if language specified
        if ($languageUid !== null && $languageUid > 0) {
            $hasTranslation = $item->hasTranslation($languageUid);
            $result .= $hasTranslation ? ' [TRANSLATED]' : ' [NOT TRANSLATED]';
        }

        // Add record counts if available
        if (!empty($recordCounts[$pageUid])) {
            foreach ($recordCounts[$pageUid] as $table => $count) {
                $result .= ' [' . $table . ': ' . $count . ']';
            }
        }

        // Add URL if available
        $url = $this->siteInformationService->generatePageUrl($pageUid);
        if (!empty($url)) {
            $result .= ' - ' . $url;
        }

        // Check if we have children but reached max depth
        $children = iterator_to_array($item->getChildren());
        $childCount = count($children);

        if ($maxDepth !== null && $maxDepth <= 0 && $childCount > 0) {
            $result .= ' (' . $childCount . ' subpages)';
        }

        // Add plugin hints if available
        if (!empty($pluginHints[$pageUid])) {
            $result .= $pluginHints[$pageUid];
        }

        $result .= PHP_EOL;

        // Render children if within depth limit
        if ($maxDepth === null || $maxDepth > 0) {
            $nextDepth = $maxDepth !== null ? $maxDepth - 1 : null;
            foreach ($children as $child) {
                $result .= $this->renderTextTree($child, $level + 1, $nextDepth, $languageUid, $recordCounts, $pluginHints);
            }
        }

        return $result;
    }
}
