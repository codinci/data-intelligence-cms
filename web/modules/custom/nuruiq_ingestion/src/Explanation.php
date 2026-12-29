<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Says in words what the codes of the engine mean for an editor.
 *
 * A code that is not here is shown as it is: a newer engine may know more.
 */
final class Explanation {

  /**
   * Explains why something failed.
   */
  public static function error(string $code): TranslatableMarkup {
    return match ($code) {
      'unsupported_format' => new TranslatableMarkup('This type of file cannot be read yet.'),
      'content_mismatch' => new TranslatableMarkup('The content of the file does not match its extension.'),
      'malformed_file' => new TranslatableMarkup('The file is damaged.'),
      'empty_document' => new TranslatableMarkup('The file is empty.'),
      'too_large' => new TranslatableMarkup('The file is too large or too complex.'),
      'encrypted_file' => new TranslatableMarkup('The file needs a password.'),
      'no_text' => new TranslatableMarkup('The file has no text that can be read, as in a scan.'),
      'timeout' => new TranslatableMarkup('Reading the file took too long.'),
      'internal_error', 'worker_lost', 'unknown' => new TranslatableMarkup('Reading the file failed. Process it again.'),
      'unreachable' => new TranslatableMarkup('The engine did not answer.'),
      'engine_outdated' => new TranslatableMarkup('The engine is older than this site and cannot process a document again. An administrator has to update it.'),
      'dispatch_error' => new TranslatableMarkup('The document could not be sent. The log tells why.'),
      default => new TranslatableMarkup('Something unexpected went wrong. Tell an administrator: @code', ['@code' => $code]),
    };
  }

  /**
   * Explains what to look at in a result.
   */
  public static function warning(string $code): TranslatableMarkup {
    return match ($code) {
      'encoding_guessed' => new TranslatableMarkup('Accents and special characters may be wrong.'),
      'delimiter_ambiguous' => new TranslatableMarkup('The columns of the table are not clear.'),
      'tracked_changes' => new TranslatableMarkup('The file has changes that nobody accepted or refused.'),
      'shifted_text' => new TranslatableMarkup('Raised or lowered digits may be read wrongly, such as 10³ as 103.'),
      'struck_text' => new TranslatableMarkup('Some text is crossed out.'),
      'text_box_moved' => new TranslatableMarkup('A text box was moved behind its paragraph.'),
      'merged_cells' => new TranslatableMarkup('A table has merged cells. The value is only in the first one.'),
      'nested_table' => new TranslatableMarkup('A table inside of another became plain text.'),
      'hidden_text' => new TranslatableMarkup('Text that readers do not see was left out. If it is secret, replace the file: it still holds that text.'),
      'equations_omitted' => new TranslatableMarkup('Equations were left out.'),
      'fields_omitted' => new TranslatableMarkup('Fields without a stored result were left out.'),
      'symbols_unreadable' => new TranslatableMarkup('Characters of symbol fonts were left out.'),
      'notes_omitted' => new TranslatableMarkup('Footnotes and endnotes were left out.'),
      'graphics_omitted' => new TranslatableMarkup('Pictures and charts were left out.'),
      'embedded_file_omitted' => new TranslatableMarkup('Files inside of the document were left out.'),
      'extension_omitted' => new TranslatableMarkup('Content of a newer program was left out.'),
      'reading_aids_omitted' => new TranslatableMarkup('Reading aids above characters were left out.'),
      'recognized_text' => new TranslatableMarkup('The text was recognised in a scan and can contain mistakes.'),
      'characters_guessed' => new TranslatableMarkup('A font does not say which characters it shows. They may be wrong.'),
      'overlapping_text' => new TranslatableMarkup('Text or lines lie on each other. Numbers may be wrong.'),
      'right_to_left' => new TranslatableMarkup('Text that runs from right to left may be in the wrong order.'),
      'damaged_content' => new TranslatableMarkup('A part of the file is damaged. Text may be missing or wrong.'),
      'columns_separated' => new TranslatableMarkup('Columns were read one after the other.'),
      'annotations_omitted' => new TranslatableMarkup('Comments or form fields were left out.'),
      'pages_without_text' => new TranslatableMarkup('Some pages have no text that can be read.'),
      default => new TranslatableMarkup('Something else to check: @code', ['@code' => $code]),
    };
  }

}
