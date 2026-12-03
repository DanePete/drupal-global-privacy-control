<?php

declare(strict_types=1);

namespace Drupal\global_privacy_control_eu_cookie_compliance\Plugin\GpcAdapter;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Path\CurrentPathStack;
use Drupal\Core\Path\PathMatcherInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\eu_cookie_compliance\Service\DisabledJavascriptManager;
use Drupal\global_privacy_control\Attribute\GpcAdapter;
use Drupal\global_privacy_control\GpcAdapterBase;
use Drupal\global_privacy_control\PageEnforcementInterface;
use Drupal\global_privacy_control\Status\StatusItem;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Applies the GPC opt-out to EU Cookie Compliance categories.
 *
 * EU Cookie Compliance consents per cookie category (cookie_category config
 * entities) and blocks the scripts listed in its "Disabled JavaScripts"
 * setting, each optionally tagged with a category. Scripts without a category
 * are the only kind in its non-category consent methods, so they are offered
 * as one more choice.
 */
#[GpcAdapter(
  id: 'eu_cookie_compliance',
  label: new TranslatableMarkup('EU Cookie Compliance'),
  consent_module: 'eu_cookie_compliance',
  weight: 10,
)]
final class EuCookieComplianceAdapter extends GpcAdapterBase implements PageEnforcementInterface {

  /**
   * The choice that stands for scripts without a category.
   */
  public const UNCATEGORIZED = '_uncategorized';

  /**
   * The "Exclude paths" EU Cookie Compliance 1.29 ships with.
   *
   * Back-office pages only; a site's own additions are reported.
   */
  public const SHIPPED_EXCLUDE_PATHS = ['/admin', '/admin/*', '/batch', '/node/add*', '/node/*/*', '/user/*/*'];

  /**
   * EU Cookie Compliance's parser of "Disabled JavaScripts".
   */
  protected DisabledJavascriptManager $disabledScripts;

  /**
   * The current path, as eu_cookie_compliance_js_alter() reads it.
   */
  protected CurrentPathStack $currentPath;

  /**
   * The path matcher eu_cookie_compliance_js_alter() uses.
   */
  protected PathMatcherInterface $pathMatcher;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   Plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param array<string, mixed> $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $adapter = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $adapter->disabledScripts = $container->get('eu_cookie_compliance.disabled_javascript_manager');
    $adapter->currentPath = $container->get('path.current');
    $adapter->pathMatcher = $container->get('path.matcher');
    return $adapter;
  }

  /**
   * Loads the cookie categories, in EU Cookie Compliance's order.
   *
   * @return array<string, \Drupal\Core\Config\Entity\ConfigEntityInterface>
   *   Categories keyed by ID.
   */
  protected function loadCategories(): array {
    return $this->loadConfigEntities('cookie_category');
  }

  /**
   * {@inheritdoc}
   */
  public function getServiceLabel(): TranslatableMarkup {
    return $this->t('Cookie categories');
  }

  /**
   * {@inheritdoc}
   */
  public function getServiceOptions(): array {
    // Categories in use first, then disabled ones.
    $enabled = [];
    $disabled = [];
    foreach ($this->loadCategories() as $id => $category) {
      $label = (string) $category->label();
      if ($category->status()) {
        $enabled[$id] = $label;
      }
      else {
        $disabled[$id] = (string) $this->t('@label (disabled)', ['@label' => $label]);
      }
    }
    $uncategorized = [static::UNCATEGORIZED => (string) $this->t('Blocked scripts without a category (every blocked script when the consent method has no categories)')];
    return $enabled + $disabled + $uncategorized;
  }

  /**
   * {@inheritdoc}
   */
  public function getGroupOptions(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  protected function getServiceMembership(): array {
    $membership = array_fill_keys(array_keys($this->loadCategories()), []);
    $membership[static::UNCATEGORIZED] = [];
    return $membership;
  }

  /**
   * {@inheritdoc}
   */
  protected function getConsentManagerCacheTags(): array {
    return ['config:cookie_category_list', 'config:eu_cookie_compliance.settings'];
  }

  /**
   * Returns the categories that "Disabled JavaScripts" assigns scripts to.
   *
   * @return array<string, int>
   *   Script counts keyed by category ID; scripts without one are counted
   *   under UNCATEGORIZED.
   */
  protected function blockedScriptCategories(): array {
    $lines = preg_split('/\R/', (string) $this->configFactory->get('eu_cookie_compliance.settings')->get('disabled_javascripts')) ?: [];
    $counts = [];
    foreach ($lines as $line) {
      $line = trim(urldecode($line));
      if ($line === '') {
        continue;
      }
      // Same rule as EU Cookie Compliance's parser: a prefix before the first
      // colon is a category, unless the line is an http(s) URL.
      $parts = explode(':', $line);
      $category = static::UNCATEGORIZED;
      if (count($parts) > 1 && (count($parts) > 2 || !in_array($parts[0], ['http', 'https'], TRUE))) {
        $category = $parts[0];
      }
      $counts[$category] = ($counts[$category] ?? 0) + 1;
    }
    return $counts;
  }

  /**
   * {@inheritdoc}
   */
  protected function checkConsentManager(array $blocked): array {
    $items = [];
    $method = (string) $this->configFactory->get('eu_cookie_compliance.settings')->get('method');
    $categories_selected = array_values(array_diff($blocked, [static::UNCATEGORIZED]));

    if ($method !== 'categories' && $categories_selected !== [] && !in_array(static::UNCATEGORIZED, $blocked, TRUE)) {
      $items[] = new StatusItem(
        'adapter_eu_cookie_compliance_method',
        $this->t('Global Privacy Control: EU Cookie Compliance'),
        $this->t('Categories not in use'),
        RequirementSeverity::Error,
        $this->t('The consent method is "@method", which does not use cookie categories, but only categories are selected. Every blocked script is uncategorized in this method; select "Blocked scripts without a category".', ['@method' => $method]),
      );
    }

    $scripts = $this->blockedScriptCategories();
    if ($scripts === []) {
      $items[] = new StatusItem(
        'adapter_eu_cookie_compliance_scripts',
        $this->t('Global Privacy Control: EU Cookie Compliance scripts'),
        $this->t('No scripts blocked'),
        RequirementSeverity::Warning,
        $this->t('EU Cookie Compliance\'s "Disabled JavaScripts" list is empty. GPC can only keep off scripts that EU Cookie Compliance blocks, so add the tracking scripts there with their category.'),
      );
    }
    else {
      $empty = array_values(array_filter($blocked, static fn (string $id): bool => !isset($scripts[$id])));
      if ($empty !== []) {
        $items[] = new StatusItem(
          'adapter_eu_cookie_compliance_empty_categories',
          $this->t('Global Privacy Control: EU Cookie Compliance scripts'),
          $this->t('Selections without scripts'),
          RequirementSeverity::Info,
          $this->t('No script in "Disabled JavaScripts" belongs to these selections, so selecting them has no effect yet: @ids.', ['@ids' => implode(', ', $empty)]),
        );
      }
    }

    $misread = $this->misreadScripts();
    if ($misread['loading'] !== [] || $misread['unreleased'] !== []) {
      $selected_loading = array_keys(array_filter($misread['loading'], static fn (string $category): bool => in_array($category, $blocked, TRUE)));
      $parts = [];
      if ($misread['loading'] !== []) {
        $parts[] = $this->t('These scripts are not held back when a library attaches them, as most are, so they load for every visitor before consent, including visitors who send the signal: @scripts.', ['@scripts' => implode(', ', array_keys($misread['loading']))]);
      }
      if ($misread['unreleased'] !== []) {
        $parts[] = $this->t('Scripts in these categories are never loaded, even after consent: @categories.', ['@categories' => implode(', ', $misread['unreleased'])]);
      }
      $items[] = new StatusItem(
        'adapter_eu_cookie_compliance_base_path',
        $this->t('Global Privacy Control: EU Cookie Compliance in a subdirectory'),
        $selected_loading !== [] ? $this->t('Selected scripts load anyway') : $this->t('Scripts misread'),
        $selected_loading !== [] ? RequirementSeverity::Error : RequirementSeverity::Warning,
        $this->t('This site is installed in a subdirectory (@path), and EU Cookie Compliance puts that path in front of what it reads from "Disabled JavaScripts". @details This is a bug in EU Cookie Compliance that this module cannot correct from outside; see "Troubleshooting" in the README.', [
          '@path' => base_path(),
          '@details' => implode(' ', array_map('strval', $parts)),
        ]),
      );
    }

    // eu_cookie_compliance_js_alter() holds back no script on a page that
    // matches "Exclude paths", so there every selected script runs for every
    // visitor, GPC visitors included.
    $excluded = $this->addedExcludePaths();
    if ($blocked !== [] && $excluded !== []) {
      $items[] = new StatusItem(
        'adapter_eu_cookie_compliance_exclude_paths',
        $this->t('Global Privacy Control: EU Cookie Compliance excluded pages'),
        $this->t('EU Cookie Compliance is off on some pages'),
        RequirementSeverity::Warning,
        $this->t('EU Cookie Compliance holds back no script on pages that match its "Exclude paths" (@paths), so the scripts of the selected categories run there for every visitor, including those who send the signal.', ['@paths' => implode(', ', $excluded)]),
      );
    }

    $required = [];
    foreach ($this->loadCategories() as $id => $category) {
      if (in_array($id, $blocked, TRUE) && $category->get('checkbox_default_state') === 'required') {
        $required[] = (string) $category->label();
      }
    }
    if ($required !== []) {
      $items[] = new StatusItem(
        'adapter_eu_cookie_compliance_required',
        $this->t('Global Privacy Control: EU Cookie Compliance required categories'),
        $this->t('Overridden for GPC visitors'),
        RequirementSeverity::Warning,
        $this->t('These categories are "required" in EU Cookie Compliance but also selected as sale, sharing or targeted advertising, so GPC visitors get them switched off: @labels.', ['@labels' => implode(', ', $required)]),
      );
    }
    return $items;
  }

  /**
   * {@inheritdoc}
   *
   * On a page that matches "Exclude paths", eu_cookie_compliance_js_alter()
   * holds back no script, so every selected script runs there. The match is
   * the one that function makes: each line, trimmed, against the current
   * (system) path.
   */
  public function getPageGap(RefinableCacheableDependencyInterface $cacheability): ?string {
    $cacheability->addCacheableDependency($this->getCacheableMetadata());
    $patterns = preg_split('/\R/', (string) $this->configFactory->get('eu_cookie_compliance.settings')->get('exclude_paths')) ?: [];
    $patterns = array_filter(array_map('trim', $patterns), static fn (string $pattern): bool => $pattern !== '');
    if ($patterns === [] || $this->getBlockedIds() === []) {
      return NULL;
    }
    $cacheability->addCacheContexts(['url.path']);
    $path = $this->currentPath->getPath();
    foreach ($patterns as $pattern) {
      if ($this->pathMatcher->matchPath($path, $pattern)) {
        return 'eu_cookie_compliance_excluded_path';
      }
    }
    return NULL;
  }

  /**
   * Returns the "Exclude paths" a site added to EU Cookie Compliance's own.
   *
   * @return list<string>
   *   Path patterns, as eu_cookie_compliance_js_alter() reads them.
   */
  protected function addedExcludePaths(): array {
    $patterns = preg_split('/\R/', (string) $this->configFactory->get('eu_cookie_compliance.settings')->get('exclude_paths')) ?: [];
    $patterns = array_filter(array_map('trim', $patterns), static fn (string $pattern): bool => $pattern !== '');
    return array_values(array_unique(array_diff($patterns, static::SHIPPED_EXCLUDE_PATHS)));
  }

  /**
   * Lists what EU Cookie Compliance misreads on a site in a subdirectory.
   *
   * EU Cookie Compliance 1.29 runs every "Disabled JavaScripts" line through
   * the file URL generator, which puts the base path in front. A local
   * script's name then matches no library asset, so its hook never removes
   * the script; a category's name gains the path too, so the generated loader
   * never releases that category's scripts after consent. This reads EU
   * Cookie Compliance's own parser, so it reports nothing once that is fixed
   * and nothing on a site at the web root.
   *
   * @return array{loading: array<string, string>, unreleased: list<string>}
   *   "loading": the category (or UNCATEGORIZED) of each local script that is
   *   not held back, keyed by the script's path; "unreleased": the categories
   *   whose scripts are never released.
   */
  protected function misreadScripts(): array {
    $result = ['loading' => [], 'unreleased' => []];
    $prefix = ltrim(base_path(), '/');
    if ($prefix === '') {
      return $result;
    }
    $parsed = $this->disabledScripts->parse((string) $this->configFactory->get('eu_cookie_compliance.settings')->get('disabled_javascripts'));
    foreach ($parsed['disabled_js'] as $item) {
      $script = (string) $item['script'];
      $misread = !UrlHelper::isExternal($script) && str_starts_with($script, $prefix);
      // Uncategorized lines go through the generator twice.
      while ($misread && str_starts_with($script, $prefix)) {
        $script = substr($script, strlen($prefix));
      }
      // The parser keeps blank lines, which come out as the base path alone.
      if (trim($script, '/') === '') {
        continue;
      }
      // Its docblock says a string, but the parser leaves NULL when a line
      // has no category; read both as "no category".
      $category = (string) $item['category'];
      if ($category !== '' && str_starts_with($category, $prefix)) {
        $category = substr($category, strlen($prefix));
        $result['unreleased'][] = $category;
      }
      if ($misread) {
        $result['loading'][$script] = $category === '' ? static::UNCATEGORIZED : $category;
      }
    }
    $result['unreleased'] = array_values(array_unique($result['unreleased']));
    return $result;
  }

}
