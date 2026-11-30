<?php

namespace Grav\Plugin\PageExport;

use Grav\Common\Data\Data;
use Grav\Common\Utils;

/** Frontend header ACLs are independent of the API's page editing/read permissions. */
class PageAccess
{
    public function __construct(private $config, private $login = null)
    {
    }

    public function allows($user, $page): bool
    {
        $defaults = $this->config->get('plugins.login', []);
        $defaults = $defaults instanceof Data ? $defaults->toArray() : (array) $defaults;
        $override = $page->header()->login ?? [];
        $options = array_merge($defaults, is_array($override) ? $override : []);

        if ($this->login !== null && is_callable([$this->login, 'isUserAuthorizedForPage'])) {
            // Reuse Login's own authorization (including third-party deny hooks).
            // Always supply the API user, not a potentially different session user.
            return $this->login->isUserAuthorizedForPage($user, $page, new Data($options));
        }

        // Fail closed for protected pages even if Login is not installed/enabled.
        $rules = (array) ($page->header()->access ?? []);
        if (!$rules && ($options['parent_acl'] ?? false)) {
            $parent = $page->parent();
            while (!$rules && $parent) {
                $rules = (array) ($parent->header()->access ?? []);
                $parent = $parent->parent();
            }
        }
        if (!$rules) {
            return true;
        }
        if ($user->authenticated && !$user->authorized) {
            return false;
        }
        // Match Grav Login: OR across rules; undefined permissions (null)
        // must not match an explicitly required false permission.
        foreach ($rules as $rule => $value) {
            if (is_int($rule)) {
                if (is_string($value) && $user->authorize($value) === true) {
                    return true;
                }
            } elseif (is_array($value)) {
                foreach ($value as $nestedRule => $nestedValue) {
                    if ($user->authorize($rule . '.' . $nestedRule) === Utils::isPositive($nestedValue)) {
                        return true;
                    }
                }
            } elseif ($user->authorize($rule) === Utils::isPositive($value)) {
                return true;
            }
        }
        return false;
    }
}
