<?php
/**
 * Campaign Manager plugin for Craft CMS 5.x
 *
 * Campaign management for Craft CMS surveys with SMS and email invitations
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\campaignmanager;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin;
use craft\console\Application as ConsoleApplication;
use craft\elements\db\ElementQuery;
use craft\events\ConfigEvent;
use craft\events\DefineBehaviorsEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterTemplateRootsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\models\FieldLayout;
use craft\queue\Queue;
use craft\services\Dashboard;
use craft\services\Elements;
use craft\services\Plugins;
use craft\services\UserPermissions;
use craft\web\Application as WebApplication;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use lindemannrock\base\helpers\ColorHelper;
use lindemannrock\base\helpers\CpNavHelper;
use lindemannrock\base\helpers\PluginHelper;
use lindemannrock\campaignmanager\behaviors\CampaignBehavior;
use lindemannrock\campaignmanager\behaviors\CampaignQueryBehavior;
use lindemannrock\campaignmanager\behaviors\FormBehavior;
use lindemannrock\campaignmanager\elements\Campaign;
use lindemannrock\campaignmanager\integrations\SmsManagerIntegration;
use lindemannrock\campaignmanager\jobs\ProcessCampaignJob;
use lindemannrock\campaignmanager\models\Settings;
use lindemannrock\campaignmanager\services\AnalyticsService;
use lindemannrock\campaignmanager\services\CampaignsService;
use lindemannrock\campaignmanager\services\EmailsService;
use lindemannrock\campaignmanager\services\RecipientsService;
use lindemannrock\campaignmanager\services\SmsService;
use lindemannrock\campaignmanager\variables\CampaignManagerVariable;
use lindemannrock\campaignmanager\web\twig\Extension;
use lindemannrock\campaignmanager\widgets\AnalyticsSummaryWidget;
use lindemannrock\campaignmanager\widgets\CampaignPerformanceWidget;
use lindemannrock\logginglibrary\LoggingLibrary;
use lindemannrock\logginglibrary\traits\LoggingTrait;
use lindemannrock\smsmanager\events\RegisterIntegrationsEvent as SmsManagerRegisterIntegrationsEvent;
use lindemannrock\smsmanager\services\IntegrationsService as SmsManagerIntegrationsService;
use verbb\formie\elements\Form;
use verbb\formie\elements\Submission;
use verbb\formie\events\SubmissionCompleteEvent;
use yii\base\Event;

/**
 * Campaign Manager Plugin
 *
 * @author    LindemannRock
 * @package   CampaignManager
 * @since     5.0.0
 *
 * @property-read AnalyticsService $analytics
 * @property-read CampaignsService $campaigns
 * @property-read RecipientsService $recipients
 * @property-read \lindemannrock\campaignmanager\services\ActivityLogsService $activityLogs
 * @property-read EmailsService $emails
 * @property-read SmsService $sms
 * @property-read Settings $settings
 * @method Settings getSettings()
 */
class CampaignManager extends Plugin
{
    use LoggingTrait;

    /**
     * @var CampaignManager|null Singleton plugin instance
     */
    public static ?CampaignManager $plugin = null;

    /**
     * @var string Plugin schema version for migrations
     */
    public string $schemaVersion = '1.0.1';

    /**
     * @var bool Whether the plugin exposes a control panel settings page
     */
    public bool $hasCpSettings = true;

    /**
     * @var bool Whether the plugin settings page is accessible when allowAdminChanges is false
     */
    public bool $hasReadOnlyCpSettings = true;

    /**
     * @var bool Whether the plugin registers a control panel section
     */
    public bool $hasCpSection = true;

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();
        self::$plugin = $this;

        // Set alias for resources
        Craft::setAlias('@lindemannrock/campaignmanager', __DIR__);

        // Bootstrap base module (logging + Twig extension + colors)
        PluginHelper::bootstrap(
            $this,
            'campaignManagerHelper',
            ['campaignManager:viewSystemLogs'],
            ['campaignManager:downloadSystemLogs'],
            [
                'logMenu' => [
                    'label' => Craft::t('campaign-manager', 'Logs'),
                    'items' => [
                        'system' => [
                            'label' => Craft::t('campaign-manager', 'System'),
                            'url' => $this->handle . '/logs',
                        ],
                        'activity' => [
                            'label' => Craft::t('campaign-manager', 'Activity'),
                            'url' => $this->handle . '/logs/activity',
                        ],
                    ],
                ],
                'colorSets' => [
                    'messageStatus' => [
                        'pending' => ColorHelper::getPaletteColor('amber'),
                        'sent' => ColorHelper::getPaletteColor('green'),
                        'delivered' => ColorHelper::getPaletteColor('teal'),
                        'opened' => ColorHelper::getPaletteColor('blue'),
                        'failed' => ColorHelper::getPaletteColor('red'),
                    ],
                ],
                'installExperience' => [
                    'headline' => Craft::t('campaign-manager', 'Campaign Manager'),
                    'body' => Craft::t('campaign-manager', 'Launch campaigns, track delivery, and manage recipients from one control panel workspace.'),
                    'ctaLabel' => Craft::t('campaign-manager', 'Open Campaign Manager'),
                    'ctaUrl' => 'campaign-manager',
                    'redirectUri' => 'campaign-manager',
                    'confettiPreset' => 'surprise',
                ],
            ]
        );
        PluginHelper::applyPluginNameFromConfig($this);
        $this->registerLoggingLibraryRefresh();

        // Set up services
        $this->setComponents([
            'analytics' => AnalyticsService::class,
            'campaigns' => CampaignsService::class,
            'recipients' => RecipientsService::class,
            'emails' => EmailsService::class,
            'sms' => SmsService::class,
            'activityLogs' => \lindemannrock\campaignmanager\services\ActivityLogsService::class,
        ]);

        // Set controller namespace based on app type
        if (Craft::$app instanceof ConsoleApplication) {
            $this->controllerNamespace = 'lindemannrock\\campaignmanager\\console\\controllers';
        }
        if (Craft::$app instanceof WebApplication) {
            $this->controllerNamespace = 'lindemannrock\\campaignmanager\\controllers';
        }

        // Register project config handlers
        $this->registerProjectConfigEventHandlers();

        // Register event handlers
        $this->registerEventHandlers();
    }

    /**
     * Refresh Logging Library availability after all plugin settings are loaded.
     */
    private function registerLoggingLibraryRefresh(): void
    {
        Event::on(
            Plugins::class,
            Plugins::EVENT_AFTER_LOAD_PLUGINS,
            function() {
                if (!PluginHelper::isPluginEnabled('logging-library')) {
                    return;
                }

                $config = LoggingLibrary::getConfig($this->handle);
                if (!is_array($config)) {
                    return;
                }

                $config['pluginHandle'] = $this->handle;
                $config['enableLogViewer'] = LoggingLibrary::areLogViewersAvailable();

                LoggingLibrary::configure($config);
            }
        );
    }

    /**
     * @inheritdoc
     */
    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        $user = Craft::$app->getUser();

        if ($item) {
            $settings = $this->getSettings();

            $item['label'] = $settings->getFullName();

            $sections = $this->getCpSections($settings);
            $item['subnav'] = CpNavHelper::buildSubnav($user, $settings, $sections);

            // Logs (system + activity) - handled by LoggingLibrary
            if (PluginHelper::isPluginEnabled('logging-library')) {
                $item = LoggingLibrary::addLogsNav($item, $this->handle, [
                    'campaignManager:viewSystemLogs',   // system logs
                    'campaignManager:viewActivityLogs', // activity logs
                ]);
            }

            // Hide from nav if no accessible subnav items
            if (empty($item['subnav'])) {
                return null;
            }
        }

        return $item;
    }

    /**
     * Get CP sections for nav + default route resolution
     *
     * @param Settings $settings
     * @param bool $includeCampaigns
     * @param bool $includeLogs
     * @return array
     * @since 5.4.0
     */
    public function getCpSections(Settings $settings, bool $includeCampaigns = true, bool $includeLogs = false): array
    {
        $sections = [];

        if ($includeCampaigns) {
            $sections[] = [
                'key' => 'campaigns',
                'label' => Craft::t('campaign-manager', 'Campaigns'),
                'url' => 'campaign-manager',
                'permissionsAll' => ['campaignManager:manageCampaigns'],
            ];
        }

        $sections[] = [
            'key' => 'recipients',
            'label' => Craft::t('campaign-manager', 'Recipients'),
            'url' => 'campaign-manager/recipients',
            'permissionsAll' => ['campaignManager:manageRecipients'],
        ];

        $sections[] = [
            'key' => 'analytics',
            'label' => Craft::t('campaign-manager', 'Analytics'),
            'url' => 'campaign-manager/analytics',
            'permissionsAll' => ['campaignManager:viewAnalytics'],
        ];

        if ($includeLogs) {
            $sections[] = [
                'key' => 'logs',
                'label' => Craft::t('campaign-manager', 'Logs'),
                'url' => 'campaign-manager/logs',
                'permissionsAny' => [
                    'campaignManager:viewSystemLogs',
                    'campaignManager:viewActivityLogs',
                ],
            ];
        }

        $sections[] = [
            'key' => 'settings',
            'label' => Craft::t('campaign-manager', 'Settings'),
            'url' => 'campaign-manager/settings',
            'permissionsAll' => ['campaignManager:manageSettings'],
        ];

        return $sections;
    }

    /**
     * @inheritdoc
     */
    public function setSettings(array|Model $settings): void
    {
        // No-op: settings come from loadFromDatabase() in createSettingsModel()
    }

    /**
     * @inheritdoc
     */
    protected function createSettingsModel(): ?Model
    {
        try {
            return Settings::loadFromDatabase();
        } catch (\Exception $e) {
            return new Settings();
        }
    }

    /**
     * @inheritdoc
     */
    public function getSettings(): ?Model
    {
        $settings = parent::getSettings();

        if ($settings) {
            PluginHelper::applyConfigOverridesToSettings($settings, 'campaign-manager');
        }

        return $settings;
    }

    /**
     * @inheritdoc
     */
    public function getSettingsResponse(): mixed
    {
        return Craft::$app->controller->redirect('campaign-manager/settings');
    }

    /**
     * @inheritdoc
     */
    public function getReadOnlySettingsResponse(): mixed
    {
        return Craft::$app->controller->redirect('campaign-manager/settings');
    }

    /**
     * Translation helper
     */
    public static function t(string $message, array $params = [], ?string $language = null): string
    {
        return Craft::t('campaign-manager', $message, $params, $language);
    }

    /**
     * Register project config event handlers for field layouts
     */
    private function registerProjectConfigEventHandlers(): void
    {
        Craft::$app->getProjectConfig()
            ->onAdd('campaign-manager.fieldLayouts.{uid}', [$this, 'handleChangedFieldLayout'])
            ->onUpdate('campaign-manager.fieldLayouts.{uid}', [$this, 'handleChangedFieldLayout'])
            ->onRemove('campaign-manager.fieldLayouts.{uid}', [$this, 'handleDeletedFieldLayout']);
    }

    /**
     * Handle field layout changes from project config
     */
    public function handleChangedFieldLayout(ConfigEvent $event): void
    {
        $uid = $event->tokenMatches[0];
        $data = $event->newValue;

        $fieldLayout = FieldLayout::createFromConfig($data);
        $fieldLayout->uid = $uid;
        $fieldLayout->type = Campaign::class;

        Craft::$app->getFields()->saveLayout($fieldLayout, false);

        $this->logInfo('Applied Campaign Manager field layout from project config', ['uid' => $uid]);
    }

    /**
     * Handle field layout deletion from project config
     */
    public function handleDeletedFieldLayout(ConfigEvent $event): void
    {
        $uid = $event->tokenMatches[0];
        $fieldLayout = Craft::$app->getFields()->getLayoutByUid($uid);

        if ($fieldLayout) {
            Craft::$app->getFields()->deleteLayoutById($fieldLayout->id);
        }
    }

    /**
     * Register all event handlers
     */
    private function registerEventHandlers(): void
    {
        Event::on(Queue::class, Queue::EVENT_BEFORE_EXEC, [ProcessCampaignJob::class, 'onReservation']);

        // Register Campaign element type
        Event::on(
            Elements::class,
            Elements::EVENT_REGISTER_ELEMENT_TYPES,
            function(RegisterComponentTypesEvent $event) {
                $event->types[] = Campaign::class;
            }
        );

        // Register behaviors on elements (for backwards compatibility with entry-based campaigns)
        Event::on(
            Element::class,
            Element::EVENT_DEFINE_BEHAVIORS,
            function(DefineBehaviorsEvent $event) {
                $event->behaviors['campaignManager'] = CampaignBehavior::class;
            }
        );

        Event::on(
            ElementQuery::class,
            ElementQuery::EVENT_DEFINE_BEHAVIORS,
            function(DefineBehaviorsEvent $event) {
                $event->behaviors['campaignManagerQuery'] = CampaignQueryBehavior::class;
            }
        );

        Event::on(
            Form::class,
            Form::EVENT_DEFINE_BEHAVIORS,
            function(DefineBehaviorsEvent $event) {
                $event->behaviors['campaignManagerForm'] = FormBehavior::class;
            }
        );

        // Handle form submissions for surveys
        Event::on(
            Submission::class,
            Submission::EVENT_AFTER_COMPLETE,
            function(SubmissionCompleteEvent $event) {
                if (!$event->command?->isInteractive() || !$event->submission || $event->submission->isSpam) {
                    return;
                }
                $submission = $event->submission;
                $invitationCode = Craft::$app->getRequest()->get('code');
                if (!is_string($invitationCode) || $invitationCode === '') {
                    return;
                }

                self::$plugin->recipients->processCampaignSubmission($submission, $invitationCode);
            }
        );

        // Register with SMS Manager's integration system (for usage tracking)
        Event::on(
            SmsManagerIntegrationsService::class,
            SmsManagerIntegrationsService::EVENT_REGISTER_INTEGRATIONS,
            function(SmsManagerRegisterIntegrationsEvent $event) {
                $event->register('campaign-manager', 'Campaign Manager', SmsManagerIntegration::class);
            }
        );

        // Register template roots
        Event::on(
            View::class,
            View::EVENT_REGISTER_CP_TEMPLATE_ROOTS,
            function(RegisterTemplateRootsEvent $event) {
                $event->roots['campaign-manager'] = __DIR__ . '/templates';
            }
        );

        Event::on(
            View::class,
            View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS,
            function(RegisterTemplateRootsEvent $event) {
                $event->roots['campaign-manager'] = __DIR__ . '/templates';
            }
        );

        // Register CP URL rules
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                $event->rules = array_merge($event->rules, $this->getCpUrlRules());
            }
        );

        // Register site URL rules
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                $event->rules['recipients/load'] = 'campaign-manager/recipients/load';
                $event->rules['recipients/delete'] = 'campaign-manager/recipients/delete-from-cp';

                $settings = $this->getSettings();
                // Use custom template or fallback to plugin's default template
                $template = $settings->invitationTemplate ?: 'campaign-manager/invite';
                $event->rules[$settings->invitationRoute] = ['template' => $template];
            }
        );

        // Register Twig variable
        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            function(Event $event) {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('campaignManager', CampaignManagerVariable::class);
            }
        );

        // Register permissions
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function(RegisterUserPermissionsEvent $event) {
                $settings = $this->getSettings();
                $event->permissions[] = [
                    'heading' => $settings->getFullName(),
                    'permissions' => $this->getPluginPermissions(),
                ];
            }
        );

        // Register dashboard widgets
        Event::on(
            Dashboard::class,
            Dashboard::EVENT_REGISTER_WIDGET_TYPES,
            function(RegisterComponentTypesEvent $event) {
                $event->types[] = AnalyticsSummaryWidget::class;
                $event->types[] = CampaignPerformanceWidget::class;
            }
        );

        // Register Twig extension
        Craft::$app->getView()->registerTwigExtension(new Extension());
    }

    /**
     * Get CP URL rules
     */
    private function getCpUrlRules(): array
    {
        return [
            // Element index (uses Craft's native element index)
            'campaign-manager' => 'campaign-manager/campaigns/index',

            // Campaign edit
            'campaign-manager/campaigns/new' => 'campaign-manager/campaigns/edit',
            'campaign-manager/campaigns/<campaignId:\d+>' => 'campaign-manager/campaigns/edit',

            // Recipients (global view)
            'campaign-manager/recipients' => 'campaign-manager/recipients/global-index',
            'campaign-manager/recipients/export' => 'campaign-manager/recipients/export',

            // Recipients (campaign-specific)
            'campaign-manager/campaigns/<campaignId:\d+>/recipients' => 'campaign-manager/recipients/index',
            'campaign-manager/campaigns/<campaignId:\d+>/add-recipient' => 'campaign-manager/recipients/add-form',
            'campaign-manager/campaigns/<campaignId:\d+>/import-recipients' => 'campaign-manager/recipients/import-form',
            'campaign-manager/campaigns/<campaignId:\d+>/map-recipients' => 'campaign-manager/recipients/map',
            'campaign-manager/campaigns/<campaignId:\d+>/export-recipients' => 'campaign-manager/recipients/export-recipients',
            'campaign-manager/recipients/export-responses' => 'campaign-manager/recipients/export-responses',

            // Analytics
            'campaign-manager/analytics' => 'campaign-manager/analytics/index',
            'campaign-manager/analytics/export' => 'campaign-manager/analytics/export',

            // Logs
            'campaign-manager/logs' => 'logging-library/logs/index',
            'campaign-manager/logs/activity' => 'campaign-manager/activity-logs/index',
            'campaign-manager/logs/activity/clear' => 'campaign-manager/activity-logs/clear',

            // Settings
            'campaign-manager/settings' => 'campaign-manager/settings/index',
            'campaign-manager/settings/field-layout' => 'campaign-manager/settings/field-layout',
        ];
    }

    /**
     * Get plugin permissions
     */
    private function getPluginPermissions(): array
    {
        return [
            'campaignManager:manageCampaigns' => [
                'label' => Craft::t('campaign-manager', 'Manage campaigns'),
                'nested' => [
                    'campaignManager:createCampaigns' => [
                        'label' => Craft::t('campaign-manager', 'Create campaigns'),
                    ],
                    'campaignManager:editCampaigns' => [
                        'label' => Craft::t('campaign-manager', 'Edit campaigns'),
                    ],
                    'campaignManager:deleteCampaigns' => [
                        'label' => Craft::t('campaign-manager', 'Delete campaigns'),
                    ],
                    'campaignManager:runCampaigns' => [
                        'label' => Craft::t('campaign-manager', 'Run campaigns'),
                    ],
                ],
            ],
            'campaignManager:manageRecipients' => [
                'label' => Craft::t('campaign-manager', 'Manage recipients'),
                'nested' => [
                    'campaignManager:addRecipients' => [
                        'label' => Craft::t('campaign-manager', 'Add recipients'),
                    ],
                    'campaignManager:importRecipients' => [
                        'label' => Craft::t('campaign-manager', 'Import recipients'),
                    ],
                    'campaignManager:exportRecipients' => [
                        'label' => Craft::t('campaign-manager', 'Export recipients'),
                    ],
                    'campaignManager:deleteRecipients' => [
                        'label' => Craft::t('campaign-manager', 'Delete recipients'),
                    ],
                ],
            ],
            'campaignManager:viewAnalytics' => [
                'label' => Craft::t('campaign-manager', 'View analytics'),
                'nested' => [
                    'campaignManager:exportAnalytics' => [
                        'label' => Craft::t('campaign-manager', 'Export analytics'),
                    ],
                ],
            ],
            'campaignManager:viewLogs' => [
                'label' => Craft::t('campaign-manager', 'View logs'),
                'nested' => [
                    'campaignManager:viewSystemLogs' => [
                        'label' => Craft::t('campaign-manager', 'View system logs'),
                        'nested' => [
                            'campaignManager:downloadSystemLogs' => [
                                'label' => Craft::t('campaign-manager', 'Download system logs'),
                            ],
                        ],
                    ],
                    'campaignManager:viewActivityLogs' => [
                        'label' => Craft::t('campaign-manager', 'View activity logs'),
                        'nested' => [
                            'campaignManager:downloadActivityLogs' => [
                                'label' => Craft::t('campaign-manager', 'Download activity logs'),
                            ],
                            'campaignManager:clearActivityLogs' => [
                                'label' => Craft::t('campaign-manager', 'Clear activity logs'),
                            ],
                        ],
                    ],
                ],
            ],
            'campaignManager:manageSettings' => [
                'label' => Craft::t('campaign-manager', 'Manage settings'),
            ],
        ];
    }
}
