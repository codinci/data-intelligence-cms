<?php

declare(strict_types=1);

namespace Drupal\nuruiq_core\EventSubscriber;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\Validation\FileValidationEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Validator\ConstraintViolation;

/**
 * Refuses documents whose content is not what their extension says.
 *
 * Core checks only the extension. This runs for every upload, in forms and
 * through the API. It looks at a few bytes: reading the document is the job of
 * the engine.
 */
final class DocumentContentSubscriber implements EventSubscriberInterface {

  private const string ZIP = "PK\x03\x04";
  // Word before 2007. Later versions use it for documents with a password.
  private const string OLD_OFFICE = "\xD0\xCF\x11\xE0";

  public function __construct(
    private readonly FileSystemInterface $fileSystem,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [FileValidationEvent::class => 'onFileValidation'];
  }

  /**
   * Adds a violation if the content is something else.
   */
  public function onFileValidation(FileValidationEvent $event): void {
    $uri = (string) $event->file->getFileUri();
    $extension = strtolower(pathinfo((string) $event->file->getFilename(), PATHINFO_EXTENSION));
    // A file that cannot be read is another problem than one with wrong
    // content.
    if (!in_array($extension, ['pdf', 'docx', 'csv'], TRUE) || !is_readable($uri)) {
      return;
    }
    $start = (string) file_get_contents($uri, length: 1024);
    $message = match (TRUE) {
      $start === '' => new TranslatableMarkup('The file is empty.'),
      $extension === 'pdf' => $this->checkPdf($start),
      $extension === 'docx' => $this->checkWord($start, $uri),
      default => $this->checkCsv($start),
    };
    if ($message) {
      $event->violations->add(new ConstraintViolation($message, NULL, [], $event->file, 'uri', $uri));
    }
  }

  /**
   * Checks a PDF file. Some programs write something in front of it.
   */
  private function checkPdf(string $start): ?TranslatableMarkup {
    return str_contains($start, '%PDF-') ? NULL : new TranslatableMarkup('This is not a PDF file, although its name ends with .pdf.');
  }

  /**
   * Checks a Word file, which is a ZIP archive with a list of what is in it.
   */
  private function checkWord(string $start, string $uri): ?TranslatableMarkup {
    if (str_starts_with($start, self::OLD_OFFICE)) {
      return new TranslatableMarkup('This is an old Word file (.doc), or one with a password. Save it as .docx without a password.');
    }
    $archive = new \ZipArchive();
    $path = $this->fileSystem->realpath($uri);
    $types = $path && $archive->open($path, \ZipArchive::RDONLY) === TRUE
      // Never more than this, whatever the archive says about its size.
      ? (string) $archive->getFromName('[Content_Types].xml', 1_000_000, \ZipArchive::FL_NOCASE)
      : '';
    // Excel and PowerPoint use the same kind of archive. The list may be in
    // UTF-16.
    return preg_match('/(wordprocessingml|ms-word)\.(document|template)(\.macroEnabled)?\.main\+xml/i', str_replace("\0", '', $types))
      ? NULL
      : new TranslatableMarkup('This is not a Word file, although its name ends with .docx.');
  }

  /**
   * Checks that a table is text. Only UTF-16 has zero bytes, after a mark.
   */
  private function checkCsv(string $start): ?TranslatableMarkup {
    $is_text = preg_match('/^(\xFF\xFE|\xFE\xFF)/', $start) || !str_contains($start, "\0");
    return $is_text && !preg_match('/^((\xEF\xBB\xBF)?\s*%PDF-|' . self::ZIP . '|' . self::OLD_OFFICE . ')/', $start)
      ? NULL
      : new TranslatableMarkup('This is not a CSV file, although its name ends with .csv. Export the table as CSV.');
  }

}
