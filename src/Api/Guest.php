<?php

declare(strict_types=1);
/**
 * TAJHOST Two-Factor Authentication for FOSSBilling.
 *
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Tajhost2fa\Api;

use Box\Mod\Tajhost2fa\Service;

class Guest extends \FOSSBilling\Api\AbstractApi
{
    /**
     * Whether the login form should show the 2FA code field before the first submit.
     *
     * @param array{area?: string} $data `area` is `admin` (staff login) or `client`
     */
    public function login_show_code(array $data = []): array
    {
        $area = strtolower((string) ($data['area'] ?? 'admin'));
        $type = $area === 'client' ? Service::TYPE_CLIENT : Service::TYPE_ADMIN;

        return [
            'visible' => $this->getService()->loginFormShowsCodeField($type),
        ];
    }
}