<?php

declare(strict_types=1);

namespace Drupal\Tests\nuruiq_core\Kernel;

use Drupal\file\Entity\File;
use Drupal\node\NodeInterface;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a document is what its extension says.
 */
#[Group('nuruiq')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
final class DocumentContentTest extends ExportedConfigTestBase {

  private const string WORD = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';
  private const string EXCEL = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';
  private const string EXCEL_MACROS = 'application/vnd.ms-excel.sheet.macroEnabled.main+xml';
  private const string SLIDES_MACROS = 'application/vnd.ms-powerpoint.presentation.macroEnabled.main+xml';

  /**
   * Returns an Office file with one part of a type.
   */
  private static function office(string $type, string $encoding = 'UTF-8'): string {
    $path = (string) tempnam(sys_get_temp_dir(), 'office');
    $archive = new \ZipArchive();
    $archive->open($path, \ZipArchive::OVERWRITE);
    $types = "<Types><Override PartName=\"/main.xml\" ContentType=\"$type\"/></Types>";
    $archive->addFromString('[Content_Types].xml', (string) mb_convert_encoding($types, $encoding, 'UTF-8'));
    $archive->close();
    $content = (string) file_get_contents($path);
    unlink($path);
    return $content;
  }

  /**
   * Provides names, contents, and a part of the message or NULL.
   */
  public static function files(): iterable {
    $word = self::office(self::WORD);
    yield 'PDF' => ['a.pdf', "%PDF-1.7\n", NULL];
    yield 'PDF after something else' => ['a.PDF', "\n\n%PDF-1.7\n", NULL];
    yield 'Word' => ['a.docx', $word, NULL];
    yield 'Word with macros' => ['a.docx', self::office('application/vnd.ms-word.document.macroEnabled.main+xml'), NULL];
    yield 'Word with a list in UTF-16' => ['a.docx', self::office(self::WORD, 'UTF-16LE'), NULL];
    yield 'CSV' => ['a.csv', "a,b\n1,2\n", NULL];
    yield 'CSV in Windows-1252' => ['a.csv', "Universit\xE9,\x801\n", NULL];
    yield 'CSV in UTF-16' => ['a.csv', "\xFF\xFEa\x00,\x00b\x00", NULL];
    yield 'other fields may have other files' => ['a.png', 'anything', NULL];
    yield 'program as PDF' => ['a.pdf', "MZ\x90\x00", 'not a PDF file'];
    yield 'page as PDF' => ['a.pdf', '<html><script>alert(1)</script></html>', 'not a PDF file'];
    yield 'PDF as Word' => ['a.docx', "%PDF-1.7\n", 'not a Word file'];
    yield 'Excel as Word' => ['a.docx', self::office(self::EXCEL), 'not a Word file'];
    yield 'Excel with macros as Word' => ['a.docx', self::office(self::EXCEL_MACROS), 'not a Word file'];
    yield 'PowerPoint with macros as Word' => ['a.docx', self::office(self::SLIDES_MACROS), 'not a Word file'];
    yield 'other archive as Word' => ['a.docx', self::office('text/plain'), 'not a Word file'];
    yield 'cut off Word' => ['a.docx', substr($word, 0, 60), 'not a Word file'];
    yield 'old Word' => ['a.docx', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", 'password'];
    yield 'Excel as CSV' => ['a.csv', self::office(self::EXCEL), 'not a CSV file'];
    yield 'picture as CSV' => ['a.csv', "\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR", 'not a CSV file'];
    yield 'PDF after something else as CSV' => ['a.csv', "\n\n%PDF-1.7\n", 'not a CSV file'];
    yield 'PDF after a mark as CSV' => ['a.csv', "\xEF\xBB\xBF%PDF-1.7\n", 'not a CSV file'];
    yield 'CSV after a mark' => ['a.csv', "\xEF\xBB\xBFa,b\n", NULL];
    yield 'nothing' => ['a.csv', '', 'empty'];
  }

  /**
   * Only what is something else is refused.
   */
  #[DataProvider('files')]
  public function testContent(string $name, string $content, ?string $expected): void {
    // As during an upload: the content is still in a file without its name.
    $uri = 'temporary://' . $this->randomMachineName();
    file_put_contents($uri, $content);
    $file = File::create(['uri' => $uri, 'filename' => $name]);
    $violations = $this->container->get('file.validator')->validate($file, []);
    $this->assertCount($expected === NULL ? 0 : 1, $violations);
    if ($expected !== NULL) {
      $this->assertStringContainsString($expected, (string) $violations->get(0)->getMessage());
    }
  }

  /**
   * Returns what is wrong with the file of a document.
   */
  private function problems(NodeInterface $node): string {
    $messages = [];
    foreach ($node->get('field_document')->validate() as $violation) {
      $messages[] = (string) $violation->getMessage();
    }
    return implode("\n", $messages);
  }

  /**
   * A document cannot be saved with such a file either.
   */
  public function testDocumentWithDisguisedFile(): void {
    $uri = 'private://' . $this->randomMachineName() . '.pdf';
    file_put_contents($uri, 'no PDF');
    $file = File::create(['uri' => $uri, 'filename' => 'report.pdf']);
    $file->save();
    $node = $this->createReport('draft', values: ['field_document' => $file->id()]);
    $this->assertStringContainsString('not a PDF file', $this->problems($node));

    // A file that is gone says nothing about its content.
    unlink($uri);
    $this->assertStringNotContainsString('not a PDF file', $this->problems($node));
  }

}
