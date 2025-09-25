<?php

namespace Multichannel\Domain\API\CategoryMapping\Services;

use Illuminate\Support\Facades\Log;
use Multichannel\Infrastructure\Core\Services\ApiService;
use Multichannel\Infrastructure\Core\Repositories\Repository;
use Multichannel\Infrastructure\Core\DataMappers\DataMapperInterface;
use Multichannel\Infrastructure\Core\Entities\EntityInterface;
use Multichannel\Domain\API\Categories\Repositories\CategoryRepository;
use Multichannel\Domain\API\Categories\Entities\CategoryEntity;
use Multichannel\Domain\API\Categories\Services\ChannelCategoryService;
use Multichannel\Domain\API\ClientStores\Entities\ClientStoreEntity;

/**
 * Service class for obtaining category mappings between client product categories and channel-specific categories.
 */
final class CategoryMappingService extends ApiService
{
    private CategoryRepository $categoryRepository;

    /**
     * CategoryMappingService constructor.
     * @param Repository $repository
     * @param DataMapperInterface $mapper
     */
    public function __construct(Repository $repository, DataMapperInterface $mapper)
    {
        parent::__construct($repository, $mapper);

        $this->categoryRepository = new CategoryRepository();
        
    }

    /**
     * Get the mapped channel category ID if available for the specified product variant.
     * Otherwise, returns an empty string.
     * Checks are done is specific order of priority:
     * 1. Attribute-level category mapping
     * 2. Tag-level category mapping
     * 3. Category-level category mapping (including parent categories)
     * 4. Brand-level category mapping 
     * @param array $variant
     * @param ClientStoreEntity $clientStore
     * @return string
     */
    public function getMappedCategoryId(array $variant, ClientStoreEntity $clientStore): string
    {
        // Check if any category mapping exists at attribute level.
        $channelCategoryId = $this->getAttributeCategoryMapping($variant['attributes'] ?? [], $clientStore->getId());

        // Check if any category mapping exists at tag level.
        if (empty($channelCategoryId) && !empty($variant['tags'])) {
            $channelCategoryId = $this->getTagCategoryMapping($variant['tags'] ?? [], $clientStore->getId());
        }

        // Check if any category mapping exists at category level.
        if (empty($channelCategoryId)) {
            Log::notice('Get Category Mapping from categories:' . json_encode($variant['category'] ?? []));
            $channelCategoryId =
                $this->getCategoryCategoryMapping($variant['category'] ?? [], $clientStore->getId());
        }

        // Check if any category mapping exists at brand level.
        if (empty($channelCategoryId)) {
            $channelCategoryId = $this->getBrandCategoryMapping($variant['brand'] ?? [], $clientStore->getId());
        }
        return $channelCategoryId;
    }

    /**
     * Get the mapped channel category if available, otherwise returns the unmapped category.
     *
     * @param array $variant
     * @param ClientStoreEntity $clientStore
     * @return EntityInterface|null
     */
    public function applyCategoryMapping(array $variant, ClientStoreEntity $clientStore): ?EntityInterface
    {
        $channelCategoryId = $this->getMappedCategoryId($variant, $clientStore);

        // Category mapping exists
        $category = null;

        if (!empty($channelCategoryId)) {
            $category = $this->replaceCategoryWithMappedCategory(
                $clientStore->getStore()->getChannel()->getName(),
                $channelCategoryId
            );
        }

        return $category;
    }

    /**
     * Get any attribute-level category mapping.
     *
     * @param array $attributes
     * @param string $clientStoreId
     * @return string
     */
    private function getAttributeCategoryMapping(array $attributes, string $clientStoreId): string
    {
        foreach ($attributes as $attribute) {
            $mapping = $this->getCategoryMapping($clientStoreId, 'attribute', $attribute['attribute_id']);

            // Return our channel category ID if we have found a mapping.
            if (!empty($mapping)) {
                return $mapping->getChannelCategoryId();
            }
        }

        return '';
    }

    /**
     * Get any tag-level category mapping.
     *
     * @param array $tags
     * @param string $clientStoreId
     * @return string
     */
    private function getTagCategoryMapping(array $tags, string $clientStoreId): string
    {
        foreach ($tags as $tag) {
            $mapping = $this->getCategoryMapping($clientStoreId, 'tag', $tag['id']);

            // Return our channel category ID if we have found a mapping.
            if (!empty($mapping)) {
                return $mapping->getChannelCategoryId();
            }
        }

        return '';
    }

    /**
     * Get any category-level category mapping.
     *
     * @param array $categories
     * @param string $clientStoreId
     * @return string
     */
    private function getCategoryCategoryMapping(array $categories, string $clientStoreId): string
    {
        foreach ($categories as $category) {
            $mapping = $this->getCategoryMapping($clientStoreId, 'category', $category['id']);

            // Return our channel category ID if we have found a mapping.
            if (!empty($mapping)) {
                return $mapping->getChannelCategoryId();
            }
        }

        return '';
    }

    /**
     * Get any brand-level category mapping.
     *
     * @param array $brand
     * @param string $clientStoreId
     * @return string
     */
    private function getBrandCategoryMapping(array $brand, string $clientStoreId): string
    {
        if (empty($brand['id'])) {
            return '';
        }

        $mapping = $this->getCategoryMapping($clientStoreId, 'brand', $brand['id']);

        return !empty($mapping) ? $mapping->getChannelCategoryId() : '';
    }

    /**
     * Replace the category name with a full mapped channel category entity if available.
     *
     * @param string $channelName
     * @param string $channelCategoryId
     * @return EntityInterface|null
     */
    private function replaceCategoryWithMappedCategory(
        string $channelName,
        string $channelCategoryId
    ): ?EntityInterface {
        return (new ChannelCategoryService())->getChannelCategory($channelName, $channelCategoryId);
    }

    /**
     * Get the category mapping for the specified client store, type and type ID.
     *
     * @param string $clientStoreId
     * @param string $type
     * @param string $typeId
     * @return EntityInterface|null
     */
    private function getCategoryMapping(string $clientStoreId, string $type, string $typeId): ?EntityInterface
    {
        // Get any existing category mapping if available.
        $categoryMapping = $this->repository->getMappingByTypeId(
            $clientStoreId, 
            $type,
            $typeId
        );

        // If the type is a category and no category mapping is available, check if any mapping exists for the
        // recursive categories.
        if ($type == 'category' && empty($categoryMapping)) {
            $category = $this->categoryRepository->findById($typeId);

            if (!empty($category)) {
                $categoryMapping = $this->getCategoryMappingRecursive($clientStoreId, $category);
            }
        }

        return $categoryMapping;
    }

    /**
     * Check if the specified category has any category mapping set for it or it's parent categories.
     *
     * @param string         $clientStoreId
     * @param CategoryEntity $categoryEntity
     * @return EntityInterface|null
     */
    private function getCategoryMappingRecursive(string $clientStoreId, CategoryEntity $categoryEntity): ?EntityInterface
    {
        $categoryMapping = $this->repository->getMappingByTypeId(
            $clientStoreId,
            'category',
            $categoryEntity->getId()
        );

        // No category mapping and we have reached the top level parent, lets bail.
        if (!$categoryMapping && !$categoryEntity->getParentId()) {
            return null;
        }

        // If we haven't found the category mapping, try again with the parent category if one exists.
        if (!$categoryMapping && !empty($categoryEntity->getParentId())) {
            $parentCategory = $this->categoryRepository->findById($categoryEntity->getParentId());

            if (!empty($parentCategory)) {
                return $this->getCategoryMappingRecursive($clientStoreId, $parentCategory);
            }
        }

        return $categoryMapping;
    }
}
