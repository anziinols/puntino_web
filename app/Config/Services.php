<?php

namespace Config;

use CodeIgniter\Config\BaseService;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    /*
     * public static function example($getShared = true)
     * {
     *     if ($getShared) {
     *         return static::getSharedInstance('example');
     *     }
     *
     *     return new \CodeIgniter\Example();
     * }
     */

    /** OpenRouter API key store (writable/credentials/openrouter-key). */
    public static function openRouterKey(bool $getShared = true): \App\Libraries\OpenRouterKeyService
    {
        return $getShared ? static::getSharedInstance('openRouterKey') : new \App\Libraries\OpenRouterKeyService();
    }

    /** AI model catalogue and feature assignments (writable/ai-settings.json). */
    public static function aiSettings(bool $getShared = true): \App\Libraries\AiSettingsService
    {
        return $getShared ? static::getSharedInstance('aiSettings') : new \App\Libraries\AiSettingsService();
    }

    /** OpenRouter client: service('openRouter')->chat('feature_key', $messages). */
    public static function openRouter(bool $getShared = true): \App\Libraries\OpenRouterService
    {
        return $getShared
            ? static::getSharedInstance('openRouter')
            : new \App\Libraries\OpenRouterService(static::openRouterKey(), static::aiSettings());
    }

    /** Git HTTPS credential used by the Updates page (writable/credentials/git-https). */
    public static function gitCredentials(bool $getShared = true): \App\Libraries\GitCredentialService
    {
        return $getShared ? static::getSharedInstance('gitCredentials') : new \App\Libraries\GitCredentialService();
    }

    /** Branch followed by updates and the last loaded branch list (writable/update-settings.json). */
    public static function updateSettings(bool $getShared = true): \App\Libraries\UpdateSettingsService
    {
        return $getShared ? static::getSharedInstance('updateSettings') : new \App\Libraries\UpdateSettingsService();
    }
}
