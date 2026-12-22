<?php

declare(strict_types=1);

namespace Drupal\wahosearch_connector\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Session\UserSession;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;

/**
 * Turns Drupal content into the documents the platform expects.
 *
 * One document is produced per published translation. Access is worked out
 * per role, so the platform knows who may see each document.
 */
class ContentNormalizer {

  /**
   * Files sent as their own documents: MIME type to document type.
   *
   * The old binary formats (doc, xls, ppt) are not sent; their text cannot be
   * read by the platform.
   */
  public const FILE_TYPES = [
    'application/pdf' => 'pdf',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
  ];

  /**
   * First user ID used for the throwaway per-role accounts.
   *
   * The entity access cache is keyed by user ID, so each role needs its own.
   */
  protected const ROLE_ACCOUNT_BASE_UID = 2147480000;

  /**
   * How deep nested Paragraphs are followed.
   */
  protected const MAX_PARAGRAPH_DEPTH = 6;

  /**
   * Per-role accounts, built once per request.
   *
   * @var \Drupal\Core\Session\AccountInterface[]|null
   */
  protected ?array $roleAccounts = NULL;

  public function __construct(
    protected ContentSelection $selection,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityTypeBundleInfoInterface $bundleInfo,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected SyncLog $log,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Builds the documents of every eligible translation of a node.
   *
   * @return array<string, array>
   *   Documents keyed by document ID. Empty when nothing may be indexed.
   */
  public function buildDocuments(NodeInterface $node): array {
    if (!$this->selection->isNodeEligible($node)) {
      return [];
    }
    $documents = [];
    foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
      $translation = $node->getTranslation($langcode);
      if (!$translation->isPublished() || !$this->selection->isPathAllowed($translation)) {
        continue;
      }
      $accounts = $this->getAllowedAccounts($translation);
      if (!$accounts) {
        continue;
      }
      if (!isset($accounts[AccountInterface::ANONYMOUS_ROLE]) && !$this->selection->includesPrivate($node->bundle())) {
        continue;
      }
      $document = $this->normalize($translation, $accounts);
      $pdfs = $this->selection->includesPdfs($node->bundle()) ? $this->buildPdfDocuments($translation, $accounts, $document) : [];
      // Fields holding a copy of the file's text are only sent when no PDF
      // carries that text, so it is not indexed twice.
      $fallback = array_keys(array_filter($this->selection->getFieldMapping($node->bundle()), fn (array $map) => !empty($map['pdf_fallback'])));
      if ($pdfs && $fallback) {
        $document = $this->normalize($translation, $accounts, $fallback);
      }
      // A content type kept out of the results sends only its files.
      if (!$this->selection->hidesPages($node->bundle())) {
        $documents[$document['id']] = $document;
      }
      $documents += $pdfs;
    }
    return $documents;
  }

  /**
   * Returns the document ID of a node translation.
   */
  public static function documentId(int|string $nodeId, string $langcode): string {
    return 'node:' . $nodeId . ':' . $langcode;
  }

  /**
   * Returns the document ID of a term.
   */
  public static function termDocumentId(int|string $termId): string {
    return 'taxonomy_term:' . $termId;
  }

  /**
   * Builds the document of a term with its name in every language.
   */
  public function normalizeTerm(TermInterface $term): array {
    $names = [];
    foreach (array_keys($term->getTranslationLanguages()) as $langcode) {
      $translation = $term->getTranslation($langcode);
      if ($translation->isPublished()) {
        $names[$langcode] = $translation->getName();
      }
    }
    $vocabulary = $this->entityTypeManager->getStorage('taxonomy_vocabulary')->load($term->bundle());
    $parents = [];
    foreach ($term->get('parent') as $item) {
      if ((int) $item->target_id > 0) {
        $parents[] = (int) $item->target_id;
      }
    }
    return [
      'id' => self::termDocumentId($term->id()),
      'tid' => (int) $term->id(),
      'uuid' => $term->uuid(),
      'vocabulary' => $term->bundle(),
      'vocabulary_label' => $vocabulary ? (string) $vocabulary->label() : $term->bundle(),
      'names' => $names,
      'parents' => $parents,
      'weight' => (int) $term->getWeight(),
    ];
  }

  /**
   * Builds the document of a single translation.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node, already switched to the translation to export.
   * @param \Drupal\Core\Session\AccountInterface[] $accounts
   *   Accounts allowed to view the node, keyed by role ID.
   */
  protected function normalize(NodeInterface $node, array $accounts, array $skipFields = []): array {
    $langcode = $node->language()->getId();
    $bundles = $this->bundleInfo->getBundleInfo('node');

    $translations = [];
    foreach (array_keys($node->getTranslationLanguages()) as $other) {
      if ($node->getTranslation($other)->isPublished()) {
        $translations[$other] = self::documentId($node->id(), $other);
      }
    }

    $fields = [];
    $taxonomy = [];
    $definitions = $this->selection->getCandidateFields($node->bundle());
    foreach ($this->selection->getFieldMapping($node->bundle()) as $fieldName => $map) {
      if (in_array($fieldName, $skipFields, TRUE)) {
        continue;
      }
      $definition = $definitions[$fieldName];
      $items = $node->get($fieldName);
      if ($items->isEmpty() || !$this->allCanView($items, $accounts)) {
        continue;
      }
      if ($this->selection->isTaxonomyField($definition)) {
        foreach ($this->exportTerms($items, $langcode, $accounts) as $term) {
          $taxonomy[] = ['field' => $map['target']] + $term;
        }
        continue;
      }
      $values = self::repairText($this->exportValues($items, $definition, $accounts, $langcode));
      if ($values) {
        $fields[$map['target']] = [
          'type' => $definition->getType(),
          'label' => (string) $definition->getLabel(),
          'role' => $map['role'],
          'values' => $values,
        ];
      }
    }

    $document = [
      'id' => self::documentId($node->id(), $langcode),
      'entity_type' => 'node',
      'entity_id' => (int) $node->id(),
      'uuid' => $node->uuid(),
      'bundle' => $node->bundle(),
      'bundle_label' => (string) ($bundles[$node->bundle()]['label'] ?? $node->bundle()),
      'langcode' => $langcode,
      'is_default_translation' => $node->isDefaultTranslation(),
      'translations' => $translations,
      'title' => TextRepair::fix((string) $node->getTitle()),
      'url' => $this->nodeUrl($node),
      'created' => gmdate('c', (int) $node->getCreatedTime()),
      'fields' => $fields,
      'taxonomy' => $taxonomy,
      'access' => [
        'public' => isset($accounts[AccountInterface::ANONYMOUS_ROLE]),
        'roles' => array_map('strval', array_keys($accounts)),
      ],
    ];
    $priority = $this->selection->getPrioritySection($node);
    if ($priority) {
      $document['priority_section'] = $priority;
    }
    // The changed date stays out of the hash, so saving a node without
    // editing anything does not send it again.
    $document['hash'] = self::fingerprint($document);
    $document['changed'] = gmdate('c', (int) $node->getChangedTime());
    return $document;
  }

  /**
   * Builds one document per file attached to a translation.
   *
   * PDF, Word, Excel and PowerPoint files (pdf, docx, xlsx, pptx) are sent. The
   * platform searches the text of the Office files on the Enterprise plan only.
   * The file itself is only uploaded when the platform asks for it.
   *
   * @return array<string, array>
   *   Documents keyed by document ID.
   */
  protected function buildPdfDocuments(NodeInterface $node, array $accounts, array $parent): array {
    $maxBytes = max(1, (int) ($this->configFactory->get('wahosearch_connector.settings')->get('pdf_max_mb') ?: 25)) * 1048576;
    $documents = [];
    foreach ($node->getFieldDefinitions() as $name => $definition) {
      $isFile = $definition->getType() === 'file';
      $isMedia = $definition->getType() === 'entity_reference' && $definition->getFieldStorageDefinition()->getSetting('target_type') === 'media';
      if (!$isFile && !$isMedia) {
        continue;
      }
      $items = $node->get($name);
      if ($items->isEmpty() || !$this->allCanView($items, $accounts)) {
        continue;
      }
      foreach ($items as $item) {
        [$file, $title] = $isFile
          ? [$item->entity, (string) $item->description]
          : $this->resolveMediaFile($item->entity, $node->language()->getId(), $accounts);
        $type = $file instanceof FileInterface ? (self::FILE_TYPES[$file->getMimeType()] ?? NULL) : NULL;
        if ($type === NULL) {
          continue;
        }
        $id = $parent['id'] . ':file:' . $file->id();
        if ((int) $file->getSize() > $maxBytes) {
          $this->log->warning('pdf', sprintf('Skipped %s, it is larger than the size limit.', $file->getFilename()), $id);
          continue;
        }
        $sha256 = is_readable($file->getFileUri()) ? hash_file('sha256', $file->getFileUri()) : FALSE;
        if ($sha256 === FALSE) {
          $this->log->warning('pdf', sprintf('Skipped %s, the file could not be read.', $file->getFilename()), $id);
          continue;
        }
        $document = [
          'id' => $id,
          'document_type' => $type,
          'entity_type' => 'node',
          'entity_id' => $parent['entity_id'],
          'uuid' => $file->uuid(),
          'bundle' => $parent['bundle'],
          'bundle_label' => $parent['bundle_label'],
          'langcode' => $parent['langcode'],
          'title' => $title !== '' ? $title : pathinfo($file->getFilename(), PATHINFO_FILENAME),
          'url' => $this->link($this->fileUrlGenerator->generateAbsoluteString($file->getFileUri())),
          'created' => gmdate('c', (int) $file->getCreatedTime()),
          'parent' => ['id' => $parent['id'], 'title' => $parent['title'], 'url' => $parent['url']],
          'file' => [
            'fid' => (int) $file->id(),
            'filename' => $file->getFilename(),
            'mime' => $file->getMimeType(),
            'size' => (int) $file->getSize(),
            'sha256' => $sha256,
          ],
          'taxonomy' => $parent['taxonomy'],
          'access' => $parent['access'],
        ];
        if (isset($parent['priority_section'])) {
          $document['priority_section'] = $parent['priority_section'];
        }
        $document['hash'] = self::fingerprint($document);
        $document['changed'] = gmdate('c', (int) $file->getChangedTime());
        $documents[$id] = $document;
      }
    }
    return $documents;
  }

  /**
   * Repairs broken accents in every text of exported values.
   */
  protected static function repairText(mixed $value): mixed {
    if (is_string($value)) {
      return TextRepair::fix($value);
    }
    if (is_array($value)) {
      return array_map([self::class, 'repairText'], $value);
    }
    return $value;
  }

  /**
   * Finds the file of a media item the allowed accounts may view.
   *
   * @return array
   *   The file or NULL, and the title to use.
   */
  protected function resolveMediaFile(mixed $media, string $langcode, array $accounts): array {
    if (!$media instanceof MediaInterface) {
      return [NULL, ''];
    }
    $media = $media->hasTranslation($langcode) ? $media->getTranslation($langcode) : $media;
    // What anonymous visitors can open is public, so it is enough that they
    // can view it. Some sites give "View media" to anonymous visitors but not
    // to logged-in users, which would otherwise hide every file.
    $checked = isset($accounts[AccountInterface::ANONYMOUS_ROLE]) ? [$accounts[AccountInterface::ANONYMOUS_ROLE]] : $accounts;
    foreach ($checked as $account) {
      if (!$media->access('view', $account)) {
        return [NULL, ''];
      }
    }
    $sourceField = $media->getSource()->getConfiguration()['source_field'] ?? '';
    if ($sourceField === '' || !$media->hasField($sourceField)) {
      return [NULL, ''];
    }
    return [$media->get($sourceField)->entity, (string) $media->label()];
  }

  /**
   * Returns the accounts that may view a translation, keyed by role ID.
   *
   * @return \Drupal\Core\Session\AccountInterface[]
   *   Allowed per-role accounts.
   */
  protected function getAllowedAccounts(NodeInterface $node): array {
    return array_filter($this->getRoleAccounts(), fn (AccountInterface $account) => $node->access('view', $account));
  }

  /**
   * Builds one throwaway account per role.
   *
   * @return \Drupal\Core\Session\AccountInterface[]
   *   Accounts keyed by role ID.
   */
  protected function getRoleAccounts(): array {
    if ($this->roleAccounts === NULL) {
      $this->roleAccounts = [];
      $offset = 0;
      foreach (array_keys($this->entityTypeManager->getStorage('user_role')->loadMultiple()) as $roleId) {
        if ($roleId === AccountInterface::ANONYMOUS_ROLE) {
          $this->roleAccounts[$roleId] = new AnonymousUserSession();
          continue;
        }
        $roles = array_values(array_unique([AccountInterface::AUTHENTICATED_ROLE, $roleId]));
        $this->roleAccounts[$roleId] = new UserSession([
          'uid' => self::ROLE_ACCOUNT_BASE_UID + $offset++,
          'roles' => $roles,
        ]);
      }
    }
    return $this->roleAccounts;
  }

  /**
   * Whether every allowed account may view a field.
   *
   * A role that can open the page but not see this field would otherwise
   * get the value through search, so the field is left out instead.
   */
  protected function allCanView(FieldItemListInterface $items, array $accounts): bool {
    foreach ($accounts as $account) {
      if (!$items->access('view', $account)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Returns the absolute URL of a translation.
   */
  protected function nodeUrl(NodeInterface $node): string {
    return $this->link(Url::fromRoute('entity.node.canonical', ['node' => $node->id()], [
      'absolute' => TRUE,
      'language' => $node->language(),
    ])->toString());
  }

  /**
   * Puts the public site address in front of a link to this site.
   *
   * Cron can run with another address than visitors use (often http instead
   * of https). With a site address set, links always use it. Only links on
   * the same host name are changed.
   */
  protected function link(string $url): string {
    $address = (string) $this->configFactory->get('wahosearch_connector.settings')->get('site_address');
    if ($address === '' || !preg_match('#^(https?://[^/]+)(.*)$#is', $url, $parts)) {
      return $url;
    }
    $sameHost = strcasecmp((string) parse_url($parts[1], PHP_URL_HOST), (string) parse_url($address, PHP_URL_HOST)) === 0;
    return $sameHost ? rtrim($address, '/') . $parts[2] : $url;
  }

  /**
   * Fingerprint of a document: a change sends it to WahoSearch again.
   *
   * An http link counts the same as its https form, so cron and visitors
   * with different addresses do not send every page again. Documents with
   * only https links keep the fingerprint of earlier versions.
   */
  public static function fingerprint(array $document): string {
    $json = json_encode($document, JSON_THROW_ON_ERROR);
    return hash('sha256', str_replace('"http:\\/\\/', '"https:\\/\\/', $json));
  }

  /**
   * Exports taxonomy references in the language of the document.
   *
   * @return array
   *   Term summaries with their ancestors, root first.
   */
  protected function exportTerms(FieldItemListInterface $items, string $langcode, array $accounts): array {
    $termStorage = $this->entityTypeManager->getStorage('taxonomy_term');
    $terms = [];
    foreach ($items as $item) {
      $term = $item->entity;
      if (!$term instanceof TermInterface) {
        continue;
      }
      $term = $term->hasTranslation($langcode) ? $term->getTranslation($langcode) : $term;
      foreach ($accounts as $account) {
        if (!$term->access('view label', $account)) {
          continue 2;
        }
      }
      $ancestors = [];
      foreach ($termStorage->loadAllParents($term->id()) as $ancestor) {
        if ((int) $ancestor->id() === (int) $term->id()) {
          continue;
        }
        $ancestor = $ancestor->hasTranslation($langcode) ? $ancestor->getTranslation($langcode) : $ancestor;
        array_unshift($ancestors, ['tid' => (int) $ancestor->id(), 'name' => $ancestor->getName()]);
      }
      $terms[] = [
        'tid' => (int) $term->id(),
        'uuid' => $term->uuid(),
        'vocabulary' => $term->bundle(),
        'name' => $term->getName(),
        'ancestors' => $ancestors,
      ];
    }
    return $terms;
  }

  /**
   * Exports the values of a non-taxonomy field.
   */
  protected function exportValues(FieldItemListInterface $items, FieldDefinitionInterface $definition, array $accounts, ?string $langcode = NULL): array {
    $values = [];
    foreach ($items as $item) {
      $value = $this->exportItem($item, $definition, $accounts, $langcode);
      if ($value !== NULL) {
        $values[] = $value;
      }
    }
    return $values;
  }

  /**
   * Exports one field value, or NULL when there is nothing to send.
   */
  protected function exportItem(FieldItemInterface $item, FieldDefinitionInterface $definition, array $accounts, ?string $langcode = NULL): mixed {
    switch ($definition->getType()) {
      case 'text':
      case 'text_long':
      case 'text_with_summary':
        $html = (string) $item->processed;
        $value = ['html' => $html, 'text' => self::htmlToText($html)];
        if ($definition->getType() === 'text_with_summary' && (string) $item->summary !== '') {
          $value['summary'] = self::htmlToText((string) $item->summary);
        }
        return $value;

      case 'list_string':
      case 'list_integer':
      case 'list_float':
        $allowed = $definition->getFieldStorageDefinition()->getSetting('allowed_values');
        return [
          'value' => $item->value,
          'label' => is_array($allowed) && isset($allowed[$item->value]) ? (string) $allowed[$item->value] : (string) $item->value,
        ];

      case 'integer':
        return (int) $item->value;

      case 'decimal':
      case 'float':
        return (float) $item->value;

      case 'boolean':
        return (bool) $item->value;

      case 'timestamp':
        return $item->value === NULL ? NULL : gmdate('c', (int) $item->value);

      case 'daterange':
        return ['start' => $item->value, 'end' => $item->end_value];

      case 'link':
        try {
          $url = Url::fromUri($item->uri, ['absolute' => TRUE])->toString();
        }
        catch (\InvalidArgumentException) {
          return NULL;
        }
        return ['url' => $url, 'title' => (string) $item->title];

      case 'image':
      case 'file':
        $file = $item->entity;
        if (!$file) {
          return NULL;
        }
        $value = [
          'url' => $this->link($this->fileUrlGenerator->generateAbsoluteString($file->getFileUri())),
          'filename' => $file->getFilename(),
          'mime' => $file->getMimeType(),
        ];
        if ($definition->getType() === 'image') {
          $value['alt'] = (string) $item->alt;
        }
        return $value;

      case 'entity_reference_revisions':
        $paragraph = $item->entity;
        if (!$paragraph instanceof ContentEntityInterface) {
          return NULL;
        }
        // An untranslatable Paragraphs field is shared by all translations and
        // reports the default one, so the language comes from the caller.
        $langcode ??= $item->getEntity()->language()->getId();
        $html = $this->paragraphHtml($paragraph, $langcode, $accounts, 0);
        return $html === '' ? NULL : ['html' => $html, 'text' => self::htmlToText($html)];

      case 'entity_reference':
        $target = $item->entity;
        if (!$target) {
          return NULL;
        }
        foreach ($accounts as $account) {
          if (!$target->access('view label', $account)) {
            return NULL;
          }
        }
        return [
          'target_type' => $target->getEntityTypeId(),
          'target_id' => (string) $target->id(),
          'label' => (string) $target->label(),
        ];

      default:
        return $item->value === NULL ? NULL : (string) $item->value;
    }
  }

  /**
   * Collects the text of a paragraph and the paragraphs nested in it.
   *
   * Text, plain text and link titles are kept, in field order. Images, files
   * and other references are left out. A paragraph that is unpublished, or
   * that one of the allowed roles may not view, adds nothing.
   */
  protected function paragraphHtml(ContentEntityInterface $paragraph, string $langcode, array $accounts, int $depth): string {
    if ($depth > self::MAX_PARAGRAPH_DEPTH) {
      return '';
    }
    if ($paragraph->hasTranslation($langcode)) {
      $paragraph = $paragraph->getTranslation($langcode);
    }
    if ($paragraph instanceof EntityPublishedInterface && !$paragraph->isPublished()) {
      return '';
    }
    foreach ($accounts as $account) {
      if (!$paragraph->access('view', $account)) {
        return '';
      }
    }

    $parts = [];
    foreach ($paragraph->getFieldDefinitions() as $name => $definition) {
      if ($definition->getFieldStorageDefinition()->isBaseField()) {
        continue;
      }
      $items = $paragraph->get($name);
      if ($items->isEmpty() || !$this->allCanView($items, $accounts)) {
        continue;
      }
      foreach ($items as $item) {
        switch ($definition->getType()) {
          case 'text':
          case 'text_long':
          case 'text_with_summary':
            $parts[] = (string) $item->processed;
            break;

          case 'string':
          case 'string_long':
            if ((string) $item->value !== '') {
              $parts[] = '<p>' . htmlspecialchars((string) $item->value, ENT_QUOTES, 'UTF-8') . '</p>';
            }
            break;

          case 'link':
            if ((string) $item->title !== '') {
              $parts[] = '<p>' . htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8') . '</p>';
            }
            break;

          case 'entity_reference_revisions':
            if ($item->entity instanceof ContentEntityInterface && $item->entity->getEntityTypeId() === 'paragraph') {
              $parts[] = $this->paragraphHtml($item->entity, $langcode, $accounts, $depth + 1);
            }
            break;
        }
      }
    }
    return implode("\n", array_filter($parts, fn (string $part) => trim($part) !== ''));
  }

  /**
   * Converts HTML to plain text without gluing words together.
   */
  public static function htmlToText(string $html): string {
    $text = preg_replace('@<(script|style)\b[^>]*>.*?</\1>@is', ' ', $html) ?? $html;
    $text = preg_replace('@<(/?(?:p|div|br|li|ul|ol|tr|td|th|h[1-6]|blockquote|section|article)\b[^>]*)>@i', ' <$1>', $text) ?? $text;
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? $text);
  }

}
