<?php declare(strict_types=1);

namespace AdvancedSearch\Permissions\Assertion;

use AdvancedSearch\Entity\SearchConfig;
use Doctrine\ORM\EntityManager;
use Laminas\Permissions\Acl\Acl;
use Laminas\Permissions\Acl\Assertion\AssertionInterface;
use Laminas\Permissions\Acl\Resource\ResourceInterface;
use Laminas\Permissions\Acl\Role\RoleInterface;
use Omeka\Entity\Site;

/**
 * Allow to edit a variant of a search config used by a site that the user can
 * update, as main search page or available search page.
 */
class CanEditVariantAssertion implements AssertionInterface
{
    /**
     * @var \Doctrine\ORM\EntityManager
     */
    protected $entityManager;

    public function __construct(EntityManager $entityManager)
    {
        $this->entityManager = $entityManager;
    }

    public function assert(Acl $acl, ?RoleInterface $role = null, ?ResourceInterface $resource = null, $privilege = null)
    {
        if (!$role || !$resource instanceof SearchConfig || !$resource->getParent() || !$resource->getId()) {
            return false;
        }
        foreach ($this->siteIds($resource->getId()) as $siteId) {
            $site = $this->entityManager->find(Site::class, $siteId);
            if ($site && $acl->isAllowed($role, $site, 'update')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get the sites that use the search config.
     */
    protected function siteIds(int $searchConfigId): array
    {
        $rows = $this->entityManager->getConnection()->executeQuery(
            "SELECT `site_id`, `id`, `value` FROM `site_setting` WHERE `id` IN ('advancedsearch_main_config', 'advancedsearch_configs')"
        )->fetchAllAssociative();
        $siteIds = [];
        foreach ($rows as $row) {
            $value = json_decode((string) $row['value'], true);
            $configIds = is_array($value) ? $value : [$value];
            if (in_array($searchConfigId, array_map('intval', $configIds), true)) {
                $siteIds[(int) $row['site_id']] = (int) $row['site_id'];
            }
        }
        return array_values($siteIds);
    }
}
