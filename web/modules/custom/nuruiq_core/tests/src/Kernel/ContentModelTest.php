<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_core\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\nuruiq_core\ReferenceData\ReferenceDataSeeder;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\TermInterface;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the exported content model and its reference data.
 */
#[Group('nuruiq')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
final class ContentModelTest extends ExportedConfigTestBase {

  /**
   * These tests run with the modules that are deployed.
   */
  public function testModuleListMatchesExport(): void {
    $deployed = $this->exportedConfig()->read('core.extension')['module'];
    // The profile and the database driver do not apply to kernel tests.
    unset($deployed['minimal'], $deployed['mysql']);
    $this->assertEqualsCanonicalizing(array_keys($deployed), self::$modules);
  }

  /**
   * The required types and vocabularies exist, and nothing else.
   */
  public function testTypesAndVocabularies(): void {
    $this->assertEqualsCanonicalizing(
      ['article', 'dataset', 'organisation', 'project', 'publication', 'research_report'],
      array_keys(NodeType::loadMultiple()),
    );
    $this->assertEqualsCanonicalizing(
      ['category', 'country', 'domain', 'indicator', 'publication_type', 'region', 'research_topic'],
      array_keys(Vocabulary::loadMultiple()),
    );
  }

  /**
   * Every document type carries the full metadata set.
   */
  #[DataProvider('documentTypes')]
  public function testDocumentMetadata(string $type): void {
    $required = [
      'field_authors', 'field_organisation', 'field_publication_date',
      'field_countries', 'field_regions', 'field_document_language',
      'field_document_version', 'field_source_url', 'field_document',
      'field_licence', 'field_access_level', 'processing_status',
    ];
    $definitions = $this->container->get('entity_field.manager')->getFieldDefinitions('node', $type);
    $this->assertSame([], array_diff($required, array_keys($definitions)));

    $document = FieldConfig::loadByName('node', $type, 'field_document');
    $this->assertSame('pdf docx csv', $document->getSetting('file_extensions'));
    // Restricted unless somebody decides otherwise.
    $this->assertSame('restricted', Node::create(['type' => $type])->get('field_access_level')->value);
  }

  /**
   * Provides the content types that hold documents.
   */
  public static function documentTypes(): array {
    return [['research_report'], ['article'], ['publication'], ['dataset']];
  }

  /**
   * Documents never land in the publicly served files directory.
   */
  public function testDocumentsArePrivate(): void {
    $this->assertSame('private', FieldStorageConfig::loadByName('node', 'field_document')->getSetting('uri_scheme'));
  }

  /**
   * Seeding is idempotent and respects editorial changes.
   */
  public function testReferenceDataSeeding(): void {
    $seeder = $this->container->get(ReferenceDataSeeder::class);
    $this->assertGreaterThan(200, $seeder->seed());

    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $terms = $storage->loadByProperties(['vid' => 'indicator', 'field_key' => 'environment.forest_cover']);
    $this->assertCount(1, $terms);
    $term = reset($terms);
    $domain = $term->get('field_domain')->entity;
    $this->assertInstanceOf(TermInterface::class, $domain);
    $this->assertSame('environment', $domain->get('field_key')->value);
    $term->setName('Tree cover')->save();

    $this->assertSame(0, $seeder->seed());
    $this->assertSame('Tree cover', $storage->loadUnchanged($term->id())->label());
  }

}
