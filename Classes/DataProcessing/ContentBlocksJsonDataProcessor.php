<?php

declare(strict_types=1);

namespace Netzbewegung\NbHeadlessContentBlocks\DataProcessing;

use Netzbewegung\NbHeadlessContentBlocks\Normalization\RecordArrayBuilder;
use TYPO3\CMS\ContentBlocks\DataProcessing\ContentTypeResolver;
use TYPO3\CMS\ContentBlocks\Definition\ContentType\ContentTypeInterface;
use TYPO3\CMS\ContentBlocks\Definition\TableDefinitionCollection;
use TYPO3\CMS\ContentBlocks\Registry\ContentBlockRegistry;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Domain\RecordFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\ContentObject\ContentDataProcessor;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\ContentObject\DataProcessorInterface;

readonly class ContentBlocksJsonDataProcessor implements DataProcessorInterface
{
    public function __construct(
        protected TableDefinitionCollection $tableDefinitionCollection,
        protected RecordFactory $recordFactory,
        protected ContentTypeResolver $contentTypeResolver,
        protected ContentBlockRegistry $contentBlockRegistry,
        protected RecordArrayBuilder $recordArrayBuilder,
        protected ContentDataProcessor $contentDataProcessor,
    ) {}

    public function process(
        ContentObjectRenderer $contentObjectRenderer,
        array $contentObjectConfiguration,
        array $processorConfiguration,
        array $processedData
    ): array {
        $table = $contentObjectRenderer->getCurrentTable();
        if (!$this->tableDefinitionCollection->hasTable($table)) {
            return $processedData;
        }

        $resolveRecord = $this->recordFactory->createResolvedRecordFromDatabaseRow(
            $table,
            $processedData['data'],
        );

        $contentTypeDefinition = $this->contentTypeResolver->resolve($resolveRecord);

        if (!$contentTypeDefinition instanceof ContentTypeInterface) {
            $processedData['data'] = $resolveRecord;
            return $processedData;
        }

        $as = $processorConfiguration['as'] ?? 'data';

        $data = $this->recordArrayBuilder->build(
            $resolveRecord,
            $this->resolveTypoScriptOptions($processorConfiguration),
            $contentObjectRenderer
        );

        $data = $this->processDataWithLocalHeadlessPhp($data, $contentTypeDefinition);

        // Process additional DataProcessors
        if (isset($processorConfiguration['dataProcessing.']) && is_array($processorConfiguration['dataProcessing.'])) {
            $additionalData = $this->processAdditionalDataProcessors($contentObjectRenderer, $processedData, $processorConfiguration);

            unset($additionalData['data']);
            unset($additionalData['current']);

            $data = array_merge($data, $additionalData);
        }

        // EXT:headless >= 4.9 / 5.0 reserves the variable names 'data' and
        // 'current' when it resolves field-level dataProcessing results, so
        // a payload exposed under 'data' (the pre-1.0 documented pattern
        // `as = data`) is ignored there. Expose it under a non-reserved
        // alias as well: EXT:headless <= 4.8 resolves the 'data' key,
        // EXT:headless >= 4.9 / 5.0 falls back to the alias. TypoScript
        // using a custom, non-reserved `as` value is returned unchanged.
        if ($as === 'data') {
            return ['data' => $data, 'contentBlockData' => $data];
        }

        return [$as => $data];
    }

    protected function resolveTypoScriptOptions(array $processorConfiguration): array
    {
        if (!isset($processorConfiguration['options.']) || !is_array($processorConfiguration['options.'])) {
            return [];
        }

        return $processorConfiguration['options.'];
    }

    protected function processDataWithLocalHeadlessPhp(array $data, ContentTypeInterface $contentType): array
    {
        $contentBlockExtPath = $this->contentBlockRegistry->getContentBlockExtPath($contentType->getName());

        $contentBlockExtPathAbsolute = GeneralUtility::getFileAbsFileName($contentBlockExtPath);

        $headlessPhpFile = $contentBlockExtPathAbsolute . '/headless.php';

        if (file_exists($headlessPhpFile)) {
            return $this->includeLocalHeadlessPhp($data, $headlessPhpFile);
        }

        return $data;
    }

    protected function includeLocalHeadlessPhp(array $data, string $headlessPhpFile): array
    {
        $result = require $headlessPhpFile;

        if (!is_array($result)) {
            if (Environment::getContext()->isDevelopment()) {
                // Fail fast while developing: a headless.php without an
                // array return is a programming error.
                throw new \RuntimeException(
                    sprintf('The headless.php "%s" must return the (modified) data array.', $headlessPhpFile),
                    1789432146,
                );
            }

            // In production the JSON response must not break because of a
            // broken headless.php (TypeError on array_merge); keep the
            // unmodified data.
            return $data;
        }

        return $result;
    }

    protected function processAdditionalDataProcessors(ContentObjectRenderer $contentObjectRenderer, array $data, array $processorConfiguration): array
    {
        return $this->contentDataProcessor->process(
            $contentObjectRenderer,
            $processorConfiguration,
            $data
        );
    }
}
