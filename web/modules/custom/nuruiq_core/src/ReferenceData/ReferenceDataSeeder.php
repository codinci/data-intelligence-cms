<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\ReferenceData;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Locale\CountryManagerInterface;

/**
 * Creates reference terms that are missing, matched on their stable key.
 *
 * Terms are content, so configuration export does not carry them. Existing
 * terms are left untouched: editors may have renamed or described them.
 */
final class ReferenceDataSeeder {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModuleExtensionList $moduleList,
    private readonly CountryManagerInterface $countryManager,
  ) {}

  /**
   * Seeds every vocabulary.
   *
   * @return int
   *   How many terms were created.
   */
  public function seed(): int {
    $path = $this->moduleList->getPath('nuruiq_core') . '/data/reference_terms.yml';
    $data = Yaml::decode((string) file_get_contents($path));

    // The key of a country is its ISO 3166-1 alpha-2 code.
    foreach ($this->countryManager->getList() as $code => $name) {
      $data['country'][$code] = ['name' => (string) $name];
    }

    $created = 0;
    $ids = [];
    // File order matters: a term may only refer to one defined before it.
    foreach ($data as $vocabulary => $terms) {
      $ids[$vocabulary] = $this->existing($vocabulary);
      foreach ($terms as $key => $values) {
        $key = (string) $key;
        if (isset($ids[$vocabulary][$key])) {
          continue;
        }
        $term = ['vid' => $vocabulary, 'field_key' => $key, 'name' => $values['name']];
        if (isset($values['domain'])) {
          $term['field_domain'] = $ids['domain'][$values['domain']]
            ?? throw new \UnexpectedValueException("Term $vocabulary:$key refers to unknown domain {$values['domain']}.");
        }
        $entity = $this->entityTypeManager->getStorage('taxonomy_term')->create($term);
        $entity->save();
        $ids[$vocabulary][$key] = (int) $entity->id();
        $created++;
      }
    }
    return $created;
  }

  /**
   * Returns term IDs of a vocabulary, indexed by stable key.
   */
  private function existing(string $vocabulary): array {
    $ids = [];
    $terms = $this->entityTypeManager->getStorage('taxonomy_term')->loadByProperties(['vid' => $vocabulary]);
    foreach ($terms as $term) {
      if (!$term->get('field_key')->isEmpty()) {
        $ids[$term->get('field_key')->value] = (int) $term->id();
      }
    }
    return $ids;
  }

}
