<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Form;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\Monitor\ProbeAccount;
use Drupal\commerce_payment_page_integrity\Page\ConfigurableSensitivePageProviderInterface;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\commerce_payment_page_integrity\Policy\PolicyBuilder;
use Drupal\Component\Utility\EmailValidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\UserInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * The module settings.
 */
class SettingsForm extends ConfigFormBase {

  use AutowireTrait;

  /**
   * Check interval presets, in seconds.
   */
  private const array INTERVALS = [3600, 21600, 43200, 86400, 604800, 1209600, 2592000];

  /**
   * The longest interval PCI DSS 11.6.1 allows without a risk analysis.
   */
  private const int WEEK = 604800;

  /**
   * Constructs a SettingsForm.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typed_config_manager
   *   The typed config manager.
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history.
   * @param \Drupal\commerce_payment_page_integrity\Monitor\ProbeAccount $probeAccount
   *   The probe account.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   * @param \Drupal\Core\Routing\RouteProviderInterface $routeProvider
   *   The route provider.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Component\Utility\EmailValidatorInterface $emailValidator
   *   The email validator.
   * @param \Drupal\commerce_payment_page_integrity\Admin\AdminFormatter $formatter
   *   The admin formatter.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $pageResolver
   *   The sensitive page resolver.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected EventLog $eventLog,
    protected ProbeAccount $probeAccount,
    protected StateInterface $state,
    protected RouteProviderInterface $routeProvider,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EmailValidatorInterface $emailValidator,
    protected AdminFormatter $formatter,
    protected SensitivePageResolver $pageResolver,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'commerce_payment_page_integrity_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return list<string>
   *   Config names.
   */
  protected function getEditableConfigNames(): array {
    return ['commerce_payment_page_integrity.settings'];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('commerce_payment_page_integrity.settings');

    $form['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Payment page policy'),
      '#options' => [
        'inventory' => $this->t('Inventory only'),
        'report_only' => $this->t('Report-only'),
        'enforce' => $this->t('Enforce'),
      ],
      'inventory' => [
        '#description' => $this->t('No policy is sent. Scripts are inventoried from customer page views and the scheduled check. Start here and authorize the scripts.'),
      ],
      'report_only' => [
        '#description' => $this->t('Browsers run everything but report scripts that are not authorized. Run this long enough to see every payment method and customer journey.'),
      ],
      'enforce' => ['#description' => $this->t('Browsers refuse scripts that are not authorized, and report them.')],
      '#default_value' => $config->get('mode'),
    ];

    foreach ($this->pageResolver->providers() as $provider) {
      if ($provider instanceof ConfigurableSensitivePageProviderInterface) {
        $key = 'provider_' . $provider->id();
        $form[$key] = $provider->buildSettings([
          '#type' => 'details',
          '#title' => $provider->settingsLabel(),
          '#open' => FALSE,
          '#tree' => TRUE,
          '#parents' => [$key],
        ], $form_state);
      }
    }
    $form['pages'] = [
      '#type' => 'details',
      '#title' => $this->t('Other payment pages'),
      '#open' => FALSE,
    ];
    $form['pages']['routes'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Other routes that are payment pages'),
      '#description' => $this->t('One route name per line: any page that collects card data or embeds a payment form, such as the page where customers add a stored payment method, or a cart page with express checkout buttons.'),
      '#default_value' => implode("\n", (array) $config->get('pages.routes')),
      '#rows' => 3,
    ];
    $form['pages']['excluded'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Excluded payment page IDs'),
      '#description' => $this->t('One payment page ID per line (see the Pages tab), for a page that matched the rules above but is not a payment page.'),
      '#default_value' => implode("\n", (array) $config->get('pages.excluded')),
      '#rows' => 2,
    ];

    $form['policy'] = [
      '#type' => 'details',
      '#title' => $this->t('Policy'),
      '#open' => FALSE,
    ];
    $form['policy']['strict_dynamic'] = [
      '#type' => 'checkbox',
      '#title' => $this->t("Let authorized scripts load further scripts ('strict-dynamic')"),
      '#description' => $this->t('Needed by Drupal AJAX and by most payment SDKs. When off, the policy falls back to a list of sources: the directories of authorized files in code, the exact authorized files in the public files directory, and the authorized external scripts. Any file in those code directories then runs without being authorized, so turning this off raises a critical alert.'),
      '#default_value' => $config->get('policy.strict_dynamic'),
    ];
    $form['policy']['monitor_descendants'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Report scripts that authorized scripts load from unauthorized sources'),
      '#description' => $this->t("Sends a second, report-only policy that lists the authorized sources without 'strict-dynamic', so scripts loaded at run time are visible too."),
      '#default_value' => $config->get('policy.monitor_descendants'),
      '#states' => ['visible' => [':input[name="strict_dynamic"]' => ['checked' => TRUE]]],
    ];
    $form['policy']['local_sri'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Add Subresource Integrity to local scripts'),
      '#description' => $this->t('Each local script carries the hash that was authorized, so browsers refuse a file modified afterwards, on this server or on its way. Turn off only if a CDN or proxy rewrites JavaScript; changes are then only detected, not refused.'),
      '#default_value' => $config->get('policy.local_sri'),
    ];
    $form['policy']['changed_script_action'] = [
      '#type' => 'radios',
      '#title' => $this->t('When an authorized local script changes on disk'),
      '#options' => [
        'block' => $this->t('Withhold its nonce until it is re-authorized (enforce mode only)'),
        'allow' => $this->t('Keep its nonce and alert, until it is re-authorized'),
      ],
      '#description' => $this->t('Either way an alert is raised, and with Subresource Integrity on, browsers refuse the modified file because it no longer matches the authorized hash. The server cannot tell a deployment from tampering: re-authorize changed files as a deployment step with <code>drush payment-page-integrity:reauthorize</code>, or on the Scripts tab.'),
      '#default_value' => $config->get('policy.changed_script_action'),
    ];
    $form['policy']['allow_unsafe_eval'] = [
      '#type' => 'checkbox',
      '#title' => $this->t("Allow eval() ('unsafe-eval')"),
      '#description' => $this->t('Weakens the policy. Only for a payment script that cannot work without it.'),
      '#default_value' => $config->get('policy.allow_unsafe_eval'),
    ];
    $lines = [];
    foreach ((array) $config->get('policy.additional_directives') as $item) {
      $lines[] = $item['directive'] . ' ' . implode(' ', $item['sources']);
    }
    $form['policy']['additional_directives'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Additional directives'),
      '#description' => $this->t('One directive per line, for example "frame-src https://js.example.test" or "connect-src \'self\' https://api.example.test". Allowed: @list. Script directives are built from the inventory.', [
        '@list' => implode(', ', PolicyBuilder::ADDITIONAL_DIRECTIVES),
      ]),
      '#default_value' => implode("\n", $lines),
      '#rows' => 4,
    ];

    $form['reporting'] = [
      '#type' => 'details',
      '#title' => $this->t('Violation reports'),
      '#open' => FALSE,
    ];
    $form['reporting']['reporting_api'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Use the Reporting API (report-to) on HTTPS'),
      '#description' => $this->t('Browsers batch reports, which costs fewer requests. report-uri is always sent for browsers without it.'),
      '#default_value' => $config->get('reporting.reporting_api'),
    ];
    $form['reporting']['sample_percent'] = [
      '#type' => 'number',
      '#title' => $this->t('Ask for reports on this percentage of payment page views'),
      '#description' => $this->t('Lower it on a busy store. The policy itself always applies to every view.'),
      '#min' => 1,
      '#max' => 100,
      '#default_value' => $config->get('reporting.sample_percent'),
      '#field_suffix' => '%',
    ];
    $form['reporting']['client_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Reports accepted per visitor per minute'),
      '#min' => 1,
      '#default_value' => $config->get('reporting.client_limit'),
    ];
    $form['reporting']['global_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Reports accepted per minute in total'),
      '#min' => 1,
      '#default_value' => $config->get('reporting.global_limit'),
    ];
    $form['reporting']['max_body_bytes'] = [
      '#type' => 'number',
      '#title' => $this->t('Largest report accepted'),
      '#min' => 1024,
      '#max' => 1048576,
      '#field_suffix' => $this->t('bytes'),
      '#default_value' => $config->get('reporting.max_body_bytes'),
    ];
    $form['reporting']['report_retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Keep reports for'),
      '#min' => 1,
      '#field_suffix' => $this->t('days'),
      '#default_value' => $config->get('reporting.retention_days'),
    ];

    $form['inventory'] = [
      '#type' => 'details',
      '#title' => $this->t('Inventory'),
      '#open' => FALSE,
    ];
    $form['inventory']['observe_live_traffic'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Inventory scripts from customer page views'),
      '#description' => $this->t('Catches what customers get that the scheduled check does not (other payment methods, roles, content). The page is read after the response is sent.'),
      '#default_value' => $config->get('inventory.observe_live_traffic'),
    ];
    $form['inventory']['observe_interval'] = [
      '#type' => 'number',
      '#title' => $this->t('Read each payment page at most once per'),
      '#min' => 0,
      '#field_suffix' => $this->t('seconds'),
      '#default_value' => $config->get('inventory.observe_interval'),
    ];
    $form['inventory']['max_pending_inline'] = [
      '#type' => 'number',
      '#title' => $this->t('Unreviewed inline scripts recorded per page'),
      '#description' => $this->t('Beyond this, an alert says that an inline script embeds per-customer data.'),
      '#min' => 1,
      '#default_value' => $config->get('inventory.max_pending_inline'),
    ];

    $form['monitor'] = [
      '#type' => 'details',
      '#title' => $this->t('Change and tamper detection'),
      '#open' => TRUE,
    ];
    $form['monitor']['monitor_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Run the scheduled check from cron'),
      '#default_value' => $config->get('monitor.enabled'),
    ];
    $options = [];
    foreach (self::INTERVALS as $seconds) {
      $options[$seconds] = $this->formatter->every($seconds);
    }
    $form['monitor']['interval'] = [
      '#type' => 'select',
      '#title' => $this->t('How often to check'),
      '#options' => $options,
      '#description' => $this->t('PCI DSS 11.6.1 requires at least weekly, or the frequency your targeted risk analysis (requirement 12.3.1) sets. Daily leaves room for a missed cron run.'),
      '#default_value' => (int) $config->get('monitor.interval'),
    ];
    $form['monitor']['risk_analysis_reference'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Targeted risk analysis reference'),
      '#description' => $this->t('Required for an interval longer than a week: where your documented targeted risk analysis is kept.'),
      '#default_value' => $config->get('monitor.risk_analysis_reference'),
      '#maxlength' => 255,
    ];
    $form['monitor']['base_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Storefront base URL'),
      '#description' => $this->t("The address customers use, so the check sees what passes through any proxy or CDN. Required when cron runs from the command line, unless Drush is given the address with --uri, and when cron runs in visitors' requests on a site without trusted host patterns."),
      '#default_value' => $config->get('monitor.base_url'),
      '#maxlength' => 512,
    ];
    $form['monitor']['file_hosts'] = [
      '#type' => 'textarea',
      '#title' => $this->t("Other addresses that serve this site's files"),
      '#description' => $this->t('One base URL per line, such as https://cdn.example.test/, when JavaScript files are served from a CDN or object store. A CDN set up through the file URL generator is recognized without this.'),
      '#default_value' => implode("\n", (array) $config->get('monitor.file_hosts')),
      '#rows' => 2,
    ];
    $probe = $this->probeAccount->load();
    $form['monitor']['probe_account'] = [
      '#type' => 'entity_autocomplete',
      '#target_type' => 'user',
      '#title' => $this->t('Probe account'),
      '#description' => $this->t('The customer account the check signs in as. Leave empty to let the module create and use its own account with no roles. Choose an existing account if checkout requires a role; it should exist for the check only, because the check signs in as it and makes carts on it (it deletes only the ones it made).'),
      '#default_value' => $probe,
      '#selection_settings' => ['include_anonymous' => FALSE],
    ];
    $form['monitor']['headers'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Security-impacting headers to monitor'),
      '#description' => $this->t('One header name per line.'),
      '#default_value' => implode("\n", (array) $config->get('monitor.headers')),
      '#rows' => 6,
    ];

    $form['alerts'] = [
      '#type' => 'details',
      '#title' => $this->t('Alerts'),
      '#open' => TRUE,
    ];
    $form['alerts']['emails'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Send alerts to'),
      '#description' => $this->t('One email address per line. When empty, alerts go to the site email address.'),
      '#default_value' => implode("\n", (array) $config->get('alerts.emails')),
      '#rows' => 3,
    ];
    $severities = [];
    foreach (AlertSeverity::cases() as $severity) {
      $severities[$severity->value] = $severity->label();
    }
    $form['alerts']['email_min_severity'] = [
      '#type' => 'select',
      '#title' => $this->t('Email alerts of at least this severity'),
      '#options' => $severities,
      '#default_value' => $config->get('alerts.email_min_severity'),
    ];
    $form['alerts']['email_hourly_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Emails per hour before the rest wait for the digest'),
      '#min' => 1,
      '#default_value' => $config->get('alerts.email_hourly_limit'),
    ];
    $form['alerts']['alert_retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Keep resolved alerts and routine history for'),
      '#description' => $this->t('At least 365 days: PCI DSS 10.5.1 keeps audit history for twelve months. Authorization decisions, settings changes and alert responses are never deleted while the module is installed.'),
      '#min' => 365,
      '#field_suffix' => $this->t('days'),
      '#default_value' => $config->get('alerts.retention_days'),
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    $interval = (int) $form_state->getValue('interval');
    if (!in_array($interval, self::INTERVALS, TRUE)) {
      $form_state->setErrorByName('interval', $this->t('Choose a check interval from the list.'));
    }
    elseif ($interval > self::WEEK && trim((string) $form_state->getValue('risk_analysis_reference')) === '') {
      $form_state->setErrorByName('risk_analysis_reference', $this->t('An interval longer than a week needs a targeted risk analysis (PCI DSS 12.3.1). Enter where it is documented.'));
    }

    $base_url = trim((string) $form_state->getValue('base_url'));
    if ($base_url !== '') {
      $parts = parse_url($base_url);
      if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), [
        'http',
        'https',
      ], TRUE) || empty($parts['host']) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])) {
        $form_state->setErrorByName('base_url', $this->t('Enter an absolute http or https URL without query string, fragment or credentials.'));
      }
    }

    // A form element shows one error, so each lists every bad value at once.
    $bad_hosts = array_values(array_filter($this->lines($form_state->getValue('file_hosts')), static function (string $url): bool {
      $parts = parse_url($url);
      return !$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], TRUE) || empty($parts['host']) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || str_contains($parts['host'], '*');
    }));
    if ($bad_hosts) {
      $form_state->setErrorByName('file_hosts', $this->t('These are not absolute http or https base URLs without wildcards, query string or credentials: %list.', [
        '%list' => implode(', ', $bad_hosts),
      ]));
    }

    $routes = $this->lines($form_state->getValue('routes'));
    $malformed = array_values(array_filter($routes, static fn (string $name): bool => !preg_match('/^[a-z0-9_.]{1,120}$/', $name)));
    if ($malformed) {
      $form_state->setErrorByName('routes', $this->t('These are not valid route names: %list.', [
        '%list' => implode(', ', $malformed),
      ]));
    }
    else {
      $missing = [];
      foreach ($routes as $route_name) {
        try {
          $this->routeProvider->getRouteByName($route_name);
        }
        catch (RouteNotFoundException) {
          $missing[] = $route_name;
        }
      }
      if ($missing) {
        $form_state->setErrorByName('routes', $this->t('These routes do not exist: %list.', [
          '%list' => implode(', ', $missing),
        ]));
      }
    }
    $this->checkLines($form_state, 'excluded', '/^[a-z0-9_.]{1,128}$/', $this->t('These are not valid page IDs:'));
    $this->checkLines($form_state, 'headers', '/^[A-Za-z0-9\-]{1,64}$/', $this->t('These are not valid header names:'));
    $invalid_emails = array_values(array_filter($this->lines($form_state->getValue('emails')), fn (string $email): bool => !$this->emailValidator->isValid($email)));
    if ($invalid_emails) {
      $form_state->setErrorByName('emails', $this->t('These are not valid email addresses: %list.', [
        '%list' => implode(', ', $invalid_emails),
      ]));
    }
    $errors = [];
    $directives = $this->parseDirectives((string) $form_state->getValue('additional_directives'), $errors);
    if ($errors) {
      $form_state->setErrorByName('additional_directives', $this->t('Fix the additional directives: @problems', [
        '@problems' => implode(' ', array_map(static fn ($error): string => strip_tags((string) $error), $errors)),
      ]));
    }
    $form_state->set('directives', $directives);

    foreach ($this->pageResolver->providers() as $provider) {
      if ($provider instanceof ConfigurableSensitivePageProviderInterface && isset($form['provider_' . $provider->id()])) {
        $provider->validateSettings($form['provider_' . $provider->id()], $form_state);
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('commerce_payment_page_integrity.settings');
    $mode = (string) $form_state->getValue('mode');
    $config
      ->set('mode', $mode)
      ->set('pages.routes', $this->lines($form_state->getValue('routes')))
      ->set('pages.excluded', $this->lines($form_state->getValue('excluded')))
      ->set('policy.strict_dynamic', (bool) $form_state->getValue('strict_dynamic'))
      ->set('policy.monitor_descendants', (bool) $form_state->getValue('monitor_descendants'))
      ->set('policy.local_sri', (bool) $form_state->getValue('local_sri'))
      ->set('policy.changed_script_action', (string) $form_state->getValue('changed_script_action'))
      ->set('policy.allow_unsafe_eval', (bool) $form_state->getValue('allow_unsafe_eval'))
      ->set('policy.additional_directives', (array) $form_state->get('directives'))
      ->set('reporting.reporting_api', (bool) $form_state->getValue('reporting_api'))
      ->set('reporting.sample_percent', (int) $form_state->getValue('sample_percent'))
      ->set('reporting.client_limit', (int) $form_state->getValue('client_limit'))
      ->set('reporting.global_limit', (int) $form_state->getValue('global_limit'))
      ->set('reporting.max_body_bytes', (int) $form_state->getValue('max_body_bytes'))
      ->set('reporting.retention_days', (int) $form_state->getValue('report_retention_days'))
      ->set('inventory.observe_live_traffic', (bool) $form_state->getValue('observe_live_traffic'))
      ->set('inventory.observe_interval', (int) $form_state->getValue('observe_interval'))
      ->set('inventory.max_pending_inline', (int) $form_state->getValue('max_pending_inline'))
      ->set('monitor.enabled', (bool) $form_state->getValue('monitor_enabled'))
      ->set('monitor.interval', (int) $form_state->getValue('interval'))
      ->set('monitor.risk_analysis_reference', trim((string) $form_state->getValue('risk_analysis_reference')))
      ->set('monitor.base_url', trim((string) $form_state->getValue('base_url')))
      ->set('monitor.file_hosts', $this->lines($form_state->getValue('file_hosts')))
      ->set('monitor.headers', array_map('strtolower', $this->lines($form_state->getValue('headers'))))
      ->set('alerts.emails', $this->lines($form_state->getValue('emails')))
      ->set('alerts.email_min_severity', (string) $form_state->getValue('email_min_severity'))
      ->set('alerts.email_hourly_limit', (int) $form_state->getValue('email_hourly_limit'))
      ->set('alerts.retention_days', (int) $form_state->getValue('alert_retention_days'))
      ->save();

    $probe_uid = (int) $form_state->getValue('probe_account');
    if ($probe_uid > 0) {
      $account = $this->entityTypeManager->getStorage('user')->load($probe_uid);
      if ($account instanceof UserInterface) {
        $this->probeAccount->set($account);
      }
    }
    elseif (!$this->probeAccount->isModuleAccount()) {
      // Back to the module's own account, created by the next check.
      $this->state->delete(ProbeAccount::STATE_UID);
    }
    foreach ($this->pageResolver->providers() as $provider) {
      if ($provider instanceof ConfigurableSensitivePageProviderInterface && isset($form['provider_' . $provider->id()])) {
        $provider->submitSettings($form['provider_' . $provider->id()], $form_state);
      }
    }
    $this->pageResolver->reset();

    // SettingsChangeSubscriber records the change, with every key that
    // changed, whatever saved it.
    parent::submitForm($form, $form_state);
  }

  /**
   * Sets one error listing the lines of a textarea that do not match.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $field
   *   The element name.
   * @param string $pattern
   *   The pattern every line must match.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $intro
   *   The start of the message.
   */
  protected function checkLines(FormStateInterface $form_state, string $field, string $pattern, TranslatableMarkup $intro): void {
    $invalid = array_values(array_filter($this->lines($form_state->getValue($field)), static fn (string $line): bool => !preg_match($pattern, $line)));
    if ($invalid) {
      $form_state->setErrorByName($field, $this->t('@intro %list.', [
        '@intro' => $intro,
        '%list' => implode(', ', $invalid),
      ]));
    }
  }

  /**
   * Splits a textarea value into trimmed, non-empty, unique lines.
   *
   * @param mixed $value
   *   The submitted value.
   *
   * @return list<string>
   *   The lines.
   */
  protected function lines(mixed $value): array {
    $lines = array_map('trim', preg_split('/\R/', (string) $value) ?: []);
    return array_values(array_unique(array_filter($lines, static fn (string $line): bool => $line !== '')));
  }

  /**
   * Parses the additional directives textarea.
   *
   * @param string $value
   *   The submitted value.
   * @param list<\Drupal\Core\StringTranslation\TranslatableMarkup> $errors
   *   Receives validation errors.
   *
   * @return list<array{directive: string, sources: list<string>}>
   *   The directives.
   */
  protected function parseDirectives(string $value, array &$errors): array {
    $errors = [];
    $directives = [];
    $seen = [];
    foreach ($this->lines($value) as $line) {
      $tokens = preg_split('/\s+/', $line) ?: [];
      $name = strtolower((string) array_shift($tokens));
      if (!in_array($name, PolicyBuilder::ADDITIONAL_DIRECTIVES, TRUE)) {
        $errors[] = $this->t('%directive cannot be added here.', ['%directive' => $name]);
        continue;
      }
      if (isset($seen[$name])) {
        $errors[] = $this->t('%directive is listed twice.', ['%directive' => $name]);
        continue;
      }
      if (!$tokens) {
        $errors[] = $this->t('%directive needs at least one source.', ['%directive' => $name]);
        continue;
      }
      foreach ($tokens as $token) {
        if (!PolicyBuilder::isValidSource($token)) {
          $errors[] = $this->t('%source is not a valid source for %directive.', [
            '%source' => $token,
            '%directive' => $name,
          ]);
          continue 2;
        }
      }
      $seen[$name] = TRUE;
      $directives[] = ['directive' => $name, 'sources' => $tokens];
    }
    return $directives;
  }

}
