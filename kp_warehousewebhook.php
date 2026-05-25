<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class Kp_Warehousewebhook extends Module
{
    private const CONFIG_ENABLED = 'KP_WAREHOUSEWEBHOOK_ENABLED';
    private const CONFIG_WEBHOOK_URL = 'KP_WAREHOUSEWEBHOOK_URL';
    private const CONFIG_WEBHOOK_SECRET = 'KP_WAREHOUSEWEBHOOK_SECRET';
    private const CONFIG_API_SHOP_ID = 'KP_WAREHOUSEWEBHOOK_API_SHOP_ID';

    public function __construct()
    {
        $this->name = 'kp_warehousewebhook';
        $this->tab = 'administration';
        $this->version = '1.1.1';
        $this->author = 'Michal';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '9.0.0', 'max' => '9.99.99'];

        parent::__construct();

        $this->displayName = $this->l('KP Warehouse Webhook');
        $this->description = $this->l('Sends order webhooks to an external OMS API on order creation and order status update.');
    }

    public function install(): bool
    {
        return parent::install()
            && $this->registerHook('actionValidateOrder')
            && $this->registerHook('actionOrderStatusPostUpdate')
            && $this->installDefaultConfiguration();
    }

    public function uninstall(): bool
    {
        $this->uninstallConfiguration();

        return parent::uninstall();
    }

    public function getContent(): string
    {
        $output = '';

        if (Tools::isSubmit('submitKpWarehouseWebhook')) {
            $output .= $this->processConfigurationForm();
        }

        if (Shop::isFeatureActive() && Shop::getContext() !== Shop::CONTEXT_SHOP) {
            $output .= $this->displayWarning(
                $this->l('Configuration is shop-specific. Select a single shop context to edit values.')
            );
        }

        return $output . $this->renderConfigurationForm();
    }

    public function hookActionValidateOrder(array $params): void
    {
        $order = $params['order'] ?? null;
        if (!$order instanceof Order || !Validate::isLoadedObject($order)) {
            return;
        }

        $status = $params['orderStatus'] ?? null;
        $this->dispatchOrderEvent(
            'order_created',
            $order,
            $status instanceof OrderState ? $status : null
        );
    }

    public function hookActionOrderStatusPostUpdate(array $params): void
    {
        $orderId = (int) ($params['id_order'] ?? 0);
        if ($orderId <= 0) {
            return;
        }

        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            return;
        }

        $status = $params['newOrderStatus'] ?? null;
        $this->dispatchOrderEvent(
            'order_status_updated',
            $order,
            $status instanceof OrderState ? $status : null
        );
    }

    private function installDefaultConfiguration(): bool
    {
        $shopIds = Shop::getShops(true, null, true);
        if (!is_array($shopIds) || empty($shopIds)) {
            $shopIds = [$this->getConfigurationShopId()];
        }

        foreach ($shopIds as $shopId) {
            $shopId = (int) $shopId;
            if ($shopId <= 0) {
                continue;
            }

            $shopGroupId = $this->getShopGroupId($shopId);

            if (!Configuration::hasKey(self::CONFIG_ENABLED, 0, $shopGroupId, $shopId)) {
                Configuration::updateValue(self::CONFIG_ENABLED, '0', false, $shopGroupId, $shopId);
            }
            if (!Configuration::hasKey(self::CONFIG_WEBHOOK_URL, 0, $shopGroupId, $shopId)) {
                Configuration::updateValue(self::CONFIG_WEBHOOK_URL, '', false, $shopGroupId, $shopId);
            }
            if (!Configuration::hasKey(self::CONFIG_WEBHOOK_SECRET, 0, $shopGroupId, $shopId)) {
                Configuration::updateValue(self::CONFIG_WEBHOOK_SECRET, '', false, $shopGroupId, $shopId);
            }
            if (!Configuration::hasKey(self::CONFIG_API_SHOP_ID, 0, $shopGroupId, $shopId)) {
                Configuration::updateValue(self::CONFIG_API_SHOP_ID, '', false, $shopGroupId, $shopId);
            }
        }

        return true;
    }

    private function uninstallConfiguration(): void
    {
        Configuration::deleteByName(self::CONFIG_ENABLED);
        Configuration::deleteByName(self::CONFIG_WEBHOOK_URL);
        Configuration::deleteByName(self::CONFIG_WEBHOOK_SECRET);
        Configuration::deleteByName(self::CONFIG_API_SHOP_ID);
    }

    private function processConfigurationForm(): string
    {
        if (Shop::isFeatureActive() && Shop::getContext() !== Shop::CONTEXT_SHOP) {
            return $this->displayError(
                $this->l('Select a single shop context before saving webhook configuration.')
            );
        }

        $enabled = (int) Tools::getValue(self::CONFIG_ENABLED, 0) === 1 ? '1' : '0';
        $apiShopId = trim((string) Tools::getValue(self::CONFIG_API_SHOP_ID, ''));
        $webhookUrl = trim((string) Tools::getValue(self::CONFIG_WEBHOOK_URL, ''));
        $webhookSecret = trim((string) Tools::getValue(self::CONFIG_WEBHOOK_SECRET, ''));

        $errors = [];
        if ($enabled === '1') {
            if ($apiShopId === '' || !Validate::isUnsignedId($apiShopId)) {
                $errors[] = $this->l('API Shop ID must be a positive integer when webhook is enabled.');
            }

            if ($webhookUrl === '' || !Validate::isUrl($webhookUrl)) {
                $errors[] = $this->l('Webhook URL must be a valid absolute URL when webhook is enabled.');
            }

            if ($webhookSecret === '') {
                $errors[] = $this->l('Webhook secret is required when webhook is enabled.');
            }
        } else {
            if ($apiShopId !== '' && !Validate::isUnsignedId($apiShopId)) {
                $errors[] = $this->l('API Shop ID must be a positive integer.');
            }
            if ($webhookUrl !== '' && !Validate::isUrl($webhookUrl)) {
                $errors[] = $this->l('Webhook URL must be a valid absolute URL.');
            }
        }

        if (!empty($errors)) {
            $output = '';
            foreach ($errors as $error) {
                $output .= $this->displayError($error);
            }

            return $output;
        }

        $shopId = $this->getConfigurationShopId();
        $shopGroupId = $this->getShopGroupId($shopId);
        $saved = Configuration::updateValue(self::CONFIG_ENABLED, $enabled, false, $shopGroupId, $shopId)
            && Configuration::updateValue(self::CONFIG_API_SHOP_ID, $apiShopId, false, $shopGroupId, $shopId)
            && Configuration::updateValue(self::CONFIG_WEBHOOK_URL, $webhookUrl, false, $shopGroupId, $shopId)
            && Configuration::updateValue(self::CONFIG_WEBHOOK_SECRET, $webhookSecret, false, $shopGroupId, $shopId);

        if (!$saved) {
            return $this->displayError($this->l('Could not save webhook configuration.'));
        }

        return $this->displayConfirmation($this->l('Webhook configuration saved.'));
    }

    private function renderConfigurationForm(): string
    {
        $shopId = $this->getConfigurationShopId();
        $shopGroupId = $this->getShopGroupId($shopId);

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->identifier = $this->identifier;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->show_toolbar = false;
        $helper->submit_action = 'submitKpWarehouseWebhook';
        $helper->fields_value = [
            self::CONFIG_ENABLED => (int) $this->getShopScopedConfigurationValue(self::CONFIG_ENABLED, $shopGroupId, $shopId, '0'),
            self::CONFIG_API_SHOP_ID => (string) $this->getShopScopedConfigurationValue(self::CONFIG_API_SHOP_ID, $shopGroupId, $shopId, ''),
            self::CONFIG_WEBHOOK_URL => (string) $this->getShopScopedConfigurationValue(self::CONFIG_WEBHOOK_URL, $shopGroupId, $shopId, ''),
            self::CONFIG_WEBHOOK_SECRET => (string) $this->getShopScopedConfigurationValue(self::CONFIG_WEBHOOK_SECRET, $shopGroupId, $shopId, ''),
        ];

        $fieldsForm = [[
            'form' => [
                'legend' => [
                    'title' => $this->l('Warehouse Webhook'),
                    'icon' => 'icon-link',
                ],
                'input' => [
                    [
                        'type' => 'switch',
                        'label' => $this->l('Enable webhook'),
                        'name' => self::CONFIG_ENABLED,
                        'is_bool' => true,
                        'values' => [
                            ['id' => self::CONFIG_ENABLED . '_on', 'value' => 1, 'label' => $this->l('Yes')],
                            ['id' => self::CONFIG_ENABLED . '_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                        'desc' => $this->l('Disabled by default. Enable only after setting URL, secret and API shop ID.'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('API shop ID'),
                        'name' => self::CONFIG_API_SHOP_ID,
                        'required' => false,
                        'desc' => $this->l('Your OMS shop ID used as shopId in payload and HMAC string.'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Webhook URL'),
                        'name' => self::CONFIG_WEBHOOK_URL,
                        'required' => false,
                        'desc' => $this->l('Target endpoint, e.g. https://api.example.com/webhooks/prestashop/{shopId}/orders'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Webhook secret'),
                        'name' => self::CONFIG_WEBHOOK_SECRET,
                        'required' => false,
                        'desc' => $this->l('Shared secret used for HMAC-SHA256 signature generation.'),
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ]];

        return $helper->generateForm($fieldsForm);
    }

    private function dispatchOrderEvent(string $eventType, Order $order, ?OrderState $status): void
    {
        $prestashopShopId = (int) $order->id_shop;
        $config = $this->getWebhookConfiguration($prestashopShopId);

        if (!$config['enabled']) {
            return;
        }

        if ($config['apiShopId'] === '' || $config['webhookUrl'] === '' || $config['webhookSecret'] === '') {
            $this->logWarning(
                'Webhook skipped due to missing configuration for shop ' . $prestashopShopId,
                (int) $order->id
            );

            return;
        }

        $statusId = $this->resolveStatusId($order, $status);
        $statusName = $this->resolveStatusName($statusId, (int) $order->id_lang, $status);
        // Backend should validate webhook freshness (for example ±300 seconds) using this timestamp.
        $timestamp = time();

        $stringToSign = implode('.', [
            (string) $config['apiShopId'],
            (string) $eventType,
            (string) ((int) $order->id),
            (string) $statusId,
            (string) $timestamp,
        ]);

        $payload = [
            'eventType' => $eventType,
            'shopId' => $config['apiShopId'],
            'prestashopShopId' => $prestashopShopId,
            'orderId' => (int) $order->id,
            'statusId' => $statusId,
            'statusName' => $statusName,
            'timestamp' => $timestamp,
            'signature' => strtolower(hash_hmac('sha256', $stringToSign, (string) $config['webhookSecret'])),
        ];

        $this->sendWebhook($config['webhookUrl'], $payload, (int) $order->id, $eventType);
    }

    private function resolveStatusId(Order $order, ?OrderState $status): int
    {
        if ($status instanceof OrderState && Validate::isLoadedObject($status)) {
            return (int) $status->id;
        }

        return max(0, (int) $order->current_state);
    }

    private function resolveStatusName(int $statusId, int $langId, ?OrderState $status): string
    {
        if ($status instanceof OrderState && Validate::isLoadedObject($status)) {
            return $this->normalizeStatusName($status->name, $langId);
        }

        if ($statusId <= 0) {
            return '';
        }

        $resolved = new OrderState($statusId, $langId);
        if (!Validate::isLoadedObject($resolved)) {
            return '';
        }

        return $this->normalizeStatusName($resolved->name, $langId);
    }

    /**
     * OrderState::name can be string or array depending on loading context.
     *
     * @param mixed $statusName
     */
    private function normalizeStatusName($statusName, int $langId): string
    {
        if (is_string($statusName)) {
            return $statusName;
        }

        if (is_array($statusName)) {
            if (isset($statusName[$langId]) && is_string($statusName[$langId])) {
                return $statusName[$langId];
            }
            $first = reset($statusName);
            if (is_string($first)) {
                return $first;
            }
        }

        return '';
    }

    private function sendWebhook(string $url, array $payload, int $orderId, string $eventType): void
    {
        $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonPayload === false) {
            $this->logError(
                'Webhook JSON encode failed: ' . json_last_error_msg(),
                $orderId
            );

            return;
        }

        $ch = curl_init();
        if ($ch === false) {
            $this->logError('Could not initialize cURL for webhook request.', $orderId);

            return;
        }

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonPayload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'User-Agent: kp_warehousewebhook/1.0.0',
            ],
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);
        $curlErrno = curl_errno($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $curlErrno !== 0) {
            $this->logError(
                sprintf(
                    'Webhook transport error for event "%s": curl_errno=%d message="%s"',
                    $eventType,
                    $curlErrno,
                    $curlError
                ),
                $orderId
            );

            return;
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $responseSnippet = trim((string) preg_replace('/\s+/', ' ', (string) $response));
            if ($responseSnippet !== '') {
                $responseSnippet = Tools::substr($responseSnippet, 0, 300);
            }

            $this->logWarning(
                sprintf(
                    'Webhook HTTP error for event "%s": status=%d response="%s"',
                    $eventType,
                    $httpCode,
                    $responseSnippet
                ),
                $orderId
            );
        }
    }

    private function getWebhookConfiguration(int $prestashopShopId): array
    {
        $shopGroupId = $this->getShopGroupId($prestashopShopId);

        return [
            'enabled' => (string) $this->getShopScopedConfigurationValue(self::CONFIG_ENABLED, $shopGroupId, $prestashopShopId, '0') === '1',
            'webhookUrl' => trim((string) $this->getShopScopedConfigurationValue(self::CONFIG_WEBHOOK_URL, $shopGroupId, $prestashopShopId, '')),
            'webhookSecret' => trim((string) $this->getShopScopedConfigurationValue(self::CONFIG_WEBHOOK_SECRET, $shopGroupId, $prestashopShopId, '')),
            'apiShopId' => trim((string) $this->getShopScopedConfigurationValue(self::CONFIG_API_SHOP_ID, $shopGroupId, $prestashopShopId, '')),
        ];
    }

    private function getShopScopedConfigurationValue(string $key, int $shopGroupId, int $shopId, string $default): string
    {
        if ($shopId <= 0) {
            return $default;
        }

        if (!Configuration::hasKey($key, 0, $shopGroupId, $shopId)) {
            return $default;
        }

        return (string) Configuration::get($key, null, $shopGroupId, $shopId, $default);
    }

    private function getShopGroupId(int $shopId): int
    {
        if ($shopId > 0 && method_exists(Shop::class, 'getGroupIdFromShopId')) {
            $resolvedGroupId = (int) Shop::getGroupIdFromShopId($shopId);
            if ($resolvedGroupId > 0) {
                return $resolvedGroupId;
            }
        }

        $contextGroupId = (int) Shop::getContextShopGroupID(true);
        if ($contextGroupId > 0) {
            return $contextGroupId;
        }

        return 0;
    }

    private function getConfigurationShopId(): int
    {
        $shopId = (int) Shop::getContextShopID(true);
        if ($shopId > 0) {
            return $shopId;
        }

        if (isset($this->context->shop->id)) {
            $shopId = (int) $this->context->shop->id;
            if ($shopId > 0) {
                return $shopId;
            }
        }

        return (int) Configuration::get('PS_SHOP_DEFAULT', null, null, null, 1);
    }

    private function logWarning(string $message, int $orderId = 0): void
    {
        PrestaShopLogger::addLog(
            '[kp_warehousewebhook] ' . $message,
            PrestaShopLogger::LOG_SEVERITY_LEVEL_WARNING,
            null,
            'Order',
            $orderId > 0 ? $orderId : null,
            true
        );
    }

    private function logError(string $message, int $orderId = 0): void
    {
        PrestaShopLogger::addLog(
            '[kp_warehousewebhook] ' . $message,
            PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR,
            null,
            'Order',
            $orderId > 0 ? $orderId : null,
            true
        );
    }
}
