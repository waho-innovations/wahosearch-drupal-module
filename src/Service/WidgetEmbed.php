<?php

declare(strict_types=1);

namespace Drupal\wahosearch_connector\Service;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Builds the search box and the markup that loads the hosted chatbot.
 *
 * Only the site ID and language reach the browser, never the secret.
 */
class WidgetEmbed {

  use StringTranslationTrait;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected LanguageManagerInterface $languageManager,
    protected StateInterface $state,
  ) {}

  /**
   * Whether the widgets have what they need to load.
   */
  public function isReady(): bool {
    $config = $this->configFactory->get('wahosearch_connector.settings');
    return $config->get('endpoint') && $config->get('site_id');
  }

  /**
   * Whether the search page is switched on.
   */
  public function isSearchPageEnabled(): bool {
    return (bool) $this->configFactory->get('wahosearch_connector.settings')->get('search_page');
  }

  /**
   * Whether visitors can filter and sort the results on the Drupal page.
   */
  public function isFiltersEnabled(): bool {
    return $this->configFactory->get('wahosearch_connector.settings')->get('search_filters') ?? TRUE;
  }

  /**
   * Whether the search box suggests searches while visitors type.
   */
  public function isSuggestionsEnabled(): bool {
    return $this->isSearchPageEnabled() && ($this->configFactory->get('wahosearch_connector.settings')->get('search_suggestions') ?? TRUE);
  }

  /**
   * Widths the search page can have.
   */
  public const WIDTHS = ['normal', 'wide', 'full'];

  /**
   * Colours of the search page an administrator can choose.
   */
  public const COLORS = ['button', 'button_text', 'link', 'text'];

  /**
   * Returns the width, extra classes and colours of the search page.
   *
   * @return array{width: string, classes: string[], colors: array<string, string>}
   *   The width (normal, wide or full), safe class names, and the chosen
   *   colours as #rrggbb, keyed by button, button_text, link and text. A
   *   colour left empty follows the theme and the dashboard.
   */
  public function pageLook(): array {
    $config = $this->configFactory->get('wahosearch_connector.settings');
    $width = $config->get('search_width');
    $classes = [];
    foreach (preg_split('/\s+/', (string) $config->get('search_class'), -1, PREG_SPLIT_NO_EMPTY) as $class) {
      $classes[] = Html::getClass($class);
    }
    $colors = [];
    foreach (self::COLORS as $key) {
      $value = (string) ($config->get('search_colors.' . $key) ?? '');
      if (preg_match('/^#[0-9a-f]{6}$/i', $value)) {
        $colors[$key] = strtolower($value);
      }
    }
    return [
      'width' => in_array($width, self::WIDTHS, TRUE) ? $width : 'normal',
      'classes' => array_values(array_unique(array_filter($classes))),
      'colors' => $colors,
    ];
  }

  /**
   * Whether the plan is a paid one (Starter, Pro or Enterprise).
   *
   * Until the platform has said which plan the site is on, it counts as paid,
   * like the search page inside Drupal.
   */
  public function isPaidPlan(): bool {
    $plan = $this->state->get(SyncManager::STATE_PLAN);
    return !is_array($plan) || ($plan['plan'] ?? '') !== 'free';
  }

  /**
   * Whether results come from the page hosted by the platform, in a frame.
   */
  public function isHostedMode(): bool {
    return !$this->planAllowsDrupalPage() || $this->configFactory->get('wahosearch_connector.settings')->get('search_mode') === 'hosted';
  }

  /**
   * Whether the plan allows the search page inside Drupal.
   *
   * The Free plan only allows the hosted page. Until the platform has said
   * which plan the site is on, the choice is left to the administrator.
   */
  public function planAllowsDrupalPage(): bool {
    $plan = $this->state->get(SyncManager::STATE_PLAN);
    return !is_array($plan) || ($plan['search_page'] ?? 'drupal') === 'drupal';
  }

  /**
   * Records that the platform only allows the hosted page.
   */
  public function rememberHostedOnly(): void {
    $plan = $this->state->get(SyncManager::STATE_PLAN);
    $this->state->set(SyncManager::STATE_PLAN, ['search_page' => 'hosted'] + (is_array($plan) ? $plan : ['plan' => '', 'time' => 0]));
    Cache::invalidateTags(['config:wahosearch_connector.settings']);
  }

  /**
   * Returns the address of the hosted search page.
   */
  public function hostedPageUrl(array $parameters): string {
    $config = $this->configFactory->get('wahosearch_connector.settings');
    return rtrim((string) $config->get('endpoint'), '/') . '/embed/' . rawurlencode((string) $config->get('site_id')) . '/search?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
  }

  /**
   * Returns the platform's origin, such as https://app.wahosearch.ca.
   */
  public function platformOrigin(): string {
    $parts = parse_url((string) $this->configFactory->get('wahosearch_connector.settings')->get('endpoint'));
    if (!isset($parts['scheme'], $parts['host'])) {
      return '';
    }
    return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
  }

  /**
   * Returns a public widget address of this website on the platform.
   *
   * For example https://app.example.ca/widget/site_x/chat. Empty when the
   * connection is not configured.
   */
  public function widgetUrl(string $path, array $parameters = []): string {
    $config = $this->configFactory->get('wahosearch_connector.settings');
    if (!$this->isReady()) {
      return '';
    }
    $url = rtrim((string) $config->get('endpoint'), '/') . '/widget/' . rawurlencode((string) $config->get('site_id')) . '/' . $path;
    return $parameters ? $url . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986) : $url;
  }

  /**
   * Whether the chatbot should load on public pages.
   */
  public function isChatbotEnabled(): bool {
    return $this->isReady() && $this->configFactory->get('wahosearch_connector.settings')->get('chatbot');
  }

  /**
   * Returns the html_head entry that loads a widget.
   */
  public function scriptTag(string $widget): array {
    $config = $this->configFactory->get('wahosearch_connector.settings');
    return [
      [
        '#type' => 'html_tag',
        '#tag' => 'script',
        '#value' => '',
        '#attributes' => [
          'src' => rtrim((string) $config->get('endpoint'), '/') . '/widget/' . $widget . '.js',
          'defer' => 'defer',
          'data-site-id' => (string) $config->get('site_id'),
          'data-language' => $this->language(),
        ],
      ],
      'wahosearch_connector_' . $widget,
    ];
  }

  /**
   * Builds the search box shown by the block.
   */
  public function searchBox(): array {
    $build = $this->searchForm('');
    $build['#attached']['library'][] = 'wahosearch_connector/search_page';
    return $build + [
      '#cache' => [
        'contexts' => ['languages:language_interface'],
        'tags' => ['config:wahosearch_connector.settings'],
      ],
    ];
  }

  /**
   * Builds a plain search form, which also works without JavaScript.
   *
   * @param string $query
   *   The words already searched.
   * @param string|null $view
   *   On the search page, its view: "ai" or "search". NULL for the block.
   */
  public function searchForm(string $query, ?string $view = NULL): array {
    $suggest = $this->isSuggestionsEnabled();
    $build = [
      '#type' => 'inline_template',
      '#template' => '<form role="search" method="get" action="{{ action }}" class="wahosearch-box{% if view %} wahosearch-box--page{% endif %}" data-wahosearch-widget="box"{% if suggest_url %} data-wahosearch-suggest="{{ suggest_url }}"{% endif %}><label for="{{ id }}">{% if view == \'ai\' %}<svg class="wahosearch-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M10 2.5l1.9 5.6 5.6 1.9-5.6 1.9L10 17.5l-1.9-5.6L2.5 10l5.6-1.9z"/><path fill="currentColor" d="M18.5 13l.9 2.6 2.6.9-2.6.9-.9 2.6-.9-2.6-2.6-.9 2.6-.9z"/></svg>{% endif %}{{ label }}</label> <div class="wahosearch-box__field"><input type="search" id="{{ id }}" name="q" value="{{ query }}" maxlength="200" autocomplete="off"{% if placeholder %} placeholder="{{ placeholder }}"{% endif %}></div> <button type="submit">{{ button }}</button>{% if view == \'search\' %}<input type="hidden" name="view" value="search">{% endif %}</form>',
      '#context' => [
        'action' => Url::fromRoute('wahosearch_connector.search_page')->toString(),
        'id' => Html::getUniqueId('wahosearch-query'),
        'label' => $view === 'ai' ? $this->t('AI-powered search') : $this->t('Search this site'),
        'placeholder' => $view === 'ai' ? $this->t('Ask a question or search for a topic') : NULL,
        'view' => $view,
        'query' => $query,
        'button' => $this->t('Search'),
        // The address has the language prefix, so suggestions come in the
        // language of the page.
        'suggest_url' => $suggest ? Url::fromRoute('wahosearch_connector.suggest')->toString() : NULL,
      ],
    ];
    if ($suggest) {
      $build['#attached']['library'][] = 'wahosearch_connector/search_suggest';
    }
    return $build;
  }

  /**
   * Returns the language of the current page.
   */
  protected function language(): string {
    return $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_INTERFACE)->getId();
  }

}
