<?php

namespace digitalpulsebe\formieflexmail\integrations\emailmarketing;

use Craft;
use craft\helpers\App;
use craft\helpers\ArrayHelper;
use GuzzleHttp\Client;
use Throwable;
use verbb\formie\attributes\Sensitive;
use verbb\formie\base\EmailMarketing;
use verbb\formie\base\Integration;
use verbb\formie\elements\Submission;
use verbb\formie\models\IntegrationCollection;
use verbb\formie\models\IntegrationConfig;
use verbb\formie\models\IntegrationField;
use verbb\formie\models\IntegrationResult;

class Flexmail extends EmailMarketing
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return 'Flexmail';
    }

    // Properties
    // =========================================================================

    #[Sensitive]
    public ?string $apiKey = null;

    #[Sensitive]
    public ?string $apiUsername = null;

    public array $defaultFields = [
        'email' => ['handle' => 'email', 'name' => 'Email', 'required' => true],
        'first_name' => ['handle' => 'first_name', 'name' => 'First Name', 'required' => false],
        'name' => ['handle' => 'name', 'name' => 'Last Name', 'required' => false],
    ];

    // Public Methods
    // =========================================================================

    public function getDescription(): string
    {
        return Craft::t('formie', 'Sign up users to your Flexmail');
    }

    public function getIconUrl(): string
    {
        return Craft::$app->getAssetManager()->getPublishedUrl('@digitalpulsebe/formieflexmail/assets/flexmail.svg', true);
    }

    public function getSettingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('formie-flexmail/integrations/email-marketing/flexmail/_plugin-settings', $this->getSettingsHtmlVariables());
    }

    public function fetchConfig(): IntegrationConfig
    {
        $settings = [];

        try {
            // Default fields
            $fields = [];
            foreach ($this->defaultFields as $defaultField) {
                $fields[] = new IntegrationField([
                    'handle' => $defaultField['handle'],
                    'name' => Craft::t('formie', $defaultField['name']),
                    'required' => $defaultField['required'],
                ]);
            }

            // Custom fields
            foreach ($this->getPaginated('custom-fields') as $field) {
                $fields[] = new IntegrationField([
                    'handle' => $field['placeholder'],
                    'name' => $field['name'] . ' (' . $field['type'] . ')',
                    'required' => false,
                ]);
            }

            // Interests
            $interests = $this->getPaginated('interests');
            $fields[] = new IntegrationField([
                'handle' => 'interests',
                'name' => Craft::t('formie', 'Interests'),
                'options' => [
                    'label' => 'Flexmail contact interests',
                    'options' => array_map(fn($interest) => ['value' => $interest['name'], 'label' => $interest['name']], $interests),
                ],
            ]);

            // Language
            $accountLanguages = $this->request('GET', 'account-contact-languages');
            $languages = $accountLanguages['languages'] ?? [];
            $fields[] = new IntegrationField([
                'handle' => 'language',
                'name' => Craft::t('formie', 'Language'),
                'required' => true,
                'options' => [
                    'label' => 'Flexmail contact languages',
                    'options' => array_map(fn($language) => ['value' => $language, 'label' => $language], $languages),
                ],
            ]);

            foreach ($this->getPaginated('sources') as $source) {
                $settings['lists'][] = new IntegrationCollection([
                    'id' => (string)$source['id'],
                    'name' => $source['name'],
                    'fields' => $fields,
                ]);
            }

            foreach ($this->getPaginated('opt-in-forms') as $source) {
                $settings['lists'][] = new IntegrationCollection([
                    'id' => 'opt_in_form-' . $source['id'],
                    'name' => $source['name'] . ' (opt-in)',
                    'fields' => $fields,
                ]);
            }
        } catch (Throwable $e) {
            Integration::apiError($this, $e);
        }

        return new IntegrationConfig($settings);
    }

    public function fetchConnection(): bool
    {
        try {
            $response = $this->request('GET', '/');
            $status = $response['status'] ?? '';
            $error = $response['detail'] ?? '';
            $user = $response['user'] ?? null;

            if ($status > 200) {
                Integration::error($this, $error, true);
                return false;
            }

            if (!$user) {
                Integration::error($this, 'Unable to find “{user}” in response.', true);
                return false;
            }
        } catch (Throwable $e) {
            Integration::apiError($this, $e);

            return false;
        }

        return true;
    }

    // Protected Methods
    // =========================================================================

    protected function executePayload(Submission $submission): IntegrationResult
    {
        $this->beginPayloadDelivery($submission);

        try {
            $fieldValues = $this->getFieldMappingValues($submission, $this->fieldMapping);

            $newInterests = ArrayHelper::remove($fieldValues, 'interests');
            $payload = $this->mapContactData($fieldValues);

            if (isset($payload['opt_in_form_id'])) {
                // The opt-in endpoint rejects empty custom fields, the contacts endpoint wants every field
                foreach ($payload['custom_fields'] ?? [] as $key => $value) {
                    if ($value == null) {
                        unset($payload['custom_fields'][$key]);
                    }
                }

                if (empty($payload['custom_fields'])) {
                    unset($payload['custom_fields']);
                }

                $this->deliverPayload($submission, 'opt-ins', $payload);

                return $this->resultForPayload(true);
            }

            $existingContact = $this->getExistingContact($fieldValues['email'] ?? '');

            if ($existingContact) {
                $contactId = $existingContact['id'];
                unset($payload['source']);
                $response = $this->deliverPayload($submission, "contacts/$contactId", $payload, 'PUT');
            } else {
                $response = $this->deliverPayload($submission, 'contacts', $payload);
                $contactId = $response['id'] ?? null;
            }

            // Cancelled by an event hook
            if ($response === false) {
                return $this->resultForPayload(true);
            }

            if ($newInterests && $contactId) {
                $this->subscribeContactToInterests($contactId, $newInterests);
            }
        } catch (Throwable $e) {
            Integration::apiError($this, $e);

            return $this->resultForPayload(false);
        }

        return $this->resultForPayload(true);
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['apiKey', 'apiUsername'], 'required'];

        return $rules;
    }

    protected function defineClient(): Client
    {
        $username = str_replace('D-', '', (string)App::parseEnv($this->apiUsername));

        return Craft::createGuzzleClient([
            'base_uri' => 'https://api.flexmail.eu/',
            'auth' => [$username, App::parseEnv($this->apiKey)],
        ]);
    }

    protected function subscribeContactToInterests(int|string $contactId, string $newInterests): void
    {
        $newInterests = array_filter(array_map('trim', explode(',', $newInterests)));

        $currentInterestIds = array_map(fn($interest) => $interest['interest_id'], $this->getPaginated("contacts/$contactId/interest-subscriptions"));
        $availableInterests = collect($this->getPaginated('interests'));

        foreach ($newInterests as $interestName) {
            $interest = $availableInterests->firstWhere('name', $interestName);

            if ($interest && !in_array($interest['id'], $currentInterestIds)) {
                $this->request('POST', "contacts/$contactId/interest-subscriptions", ['json' => ['interest_id' => $interest['id']]]);
            }
        }
    }

    protected function getPaginated(string $uri, array $options = []): array
    {
        $limit = 250;
        $offset = 0;

        $options['query']['limit'] = $limit;
        $options['query']['offset'] = $offset;
        $response = $this->request('GET', $uri, $options);

        $total = $response['total'] ?? 0;
        $items = $response['_embedded']['item'] ?? [];

        while ($total > ($offset + $limit)) {
            $offset += $limit;
            $options['query']['offset'] = $offset;
            $response = $this->request('GET', $uri, $options);
            $items = array_merge($items, $response['_embedded']['item'] ?? []);
        }

        return array_map(function($item) {
            unset($item['_links']);

            return $item;
        }, $items);
    }

    protected function mapContactData(array $fieldValues): array
    {
        $targetSource = (string)$this->listId;

        if (str_contains($targetSource, 'opt_in_form-')) {
            $data = ['opt_in_form_id' => (int)str_replace('opt_in_form-', '', $targetSource)];
        } else {
            $data = ['source' => (int)$targetSource];
        }

        // Default fields
        foreach (array_merge(array_keys($this->defaultFields), ['language']) as $key) {
            $data[$key] = ArrayHelper::remove($fieldValues, $key) ?? '';
        }

        // Custom fields
        $data['custom_fields'] = [];

        foreach ($this->getPaginated('custom-fields') as $customField) {
            $key = $customField['placeholder'];
            $value = ArrayHelper::remove($fieldValues, $key);

            if ($value) {
                if ($customField['type'] == 'multiple_choice' && !is_array($value)) {
                    $value = array_values(array_filter(array_map('trim', explode(',', $value))));
                } elseif ($customField['type'] == 'numeric') {
                    $value = (float)$value;
                } elseif ($customField['type'] == 'date') {
                    $value = date('Y-m-d', strtotime($value));
                }
            }

            $data['custom_fields'][$key] = $value;
        }

        if (empty($data['custom_fields'])) {
            unset($data['custom_fields']);
        }

        return $data;
    }

    protected function getExistingContact(string $email): ?array
    {
        if ($email === '') {
            return null;
        }

        foreach ($this->getPaginated('contacts', ['query' => ['email' => $email]]) as $contact) {
            if (isset($contact['email']) && strcasecmp(trim($contact['email']), trim($email)) === 0) {
                return $contact;
            }
        }

        return null;
    }
}
