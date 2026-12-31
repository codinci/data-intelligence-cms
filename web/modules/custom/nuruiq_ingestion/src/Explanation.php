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
   * Whether a warning belongs on the page with the figures.
   */
  public static function isAboutFigures(string $code): bool {
    return in_array($code, [
      'figures_incomplete',
      'figures_truncated',
      'figures_unavailable',
      'figures_not_searched',
      'domain_unsupported',
      'decisions_lost',
      'decisions_refused',
    ], TRUE);
  }

  /**
   * Explains why the engine is not certain about a figure.
   */
  public static function doubt(string $code): TranslatableMarkup {
    return match ($code) {
      'doubtful_text' => new TranslatableMarkup('The text of the document may be wrong.'),
      'period_missing' => new TranslatableMarkup('The document does not say for which period, at least not nearby.'),
      'place_missing' => new TranslatableMarkup('The document does not say for which place, at least not nearby.'),
      'place_unknown' => new TranslatableMarkup('The place is not in our list. It may be a part of a country.'),
      'out_of_range' => new TranslatableMarkup('The value is unusually high or low.'),
      'bound' => new TranslatableMarkup('The value is a limit, as in "more than".'),
      'several_measures' => new TranslatableMarkup('It could be another measure.'),
      'several_periods' => new TranslatableMarkup('Several periods are named.'),
      'several_places' => new TranslatableMarkup('Several places are named.'),
      'several_values' => new TranslatableMarkup('The same sentence or table has another value for this.'),
      'in_future' => new TranslatableMarkup('The period is after the publication.'),
      'part_in_title', 'part_in_sentence' => new TranslatableMarkup('It may be only a part, or a target.'),
      'sentence_not_understood' => new TranslatableMarkup('The sentence has words that can change the meaning.'),
      'title_not_understood' => new TranslatableMarkup('The title of the table has words that can change the meaning.'),
      'measure_from_context' => new TranslatableMarkup('What was measured is from the sentence before.'),
      'period_from_context' => new TranslatableMarkup('The period is from the sentence before.'),
      'place_from_context' => new TranslatableMarkup('The place is from the sentence before.'),
      'place_from_document' => new TranslatableMarkup('The place is the country of the document.'),
      'split_year' => new TranslatableMarkup('The year does not start in January.'),
      'label_not_understood' => new TranslatableMarkup('A label of the table has words that can change the meaning.'),
      'decimal_comma' => new TranslatableMarkup('The comma can separate thousands or decimals.'),
      'note_not_understood' => new TranslatableMarkup('A note or another column can change the meaning.'),
      'marked_value' => new TranslatableMarkup('It has a mark that points to a note.'),
      'approximate' => new TranslatableMarkup('The value is approximate.'),
      default => new TranslatableMarkup('Something else to check: @code', ['@code' => $code]),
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
      'figures_incomplete' => new TranslatableMarkup('Not the whole text was searched for figures. It is too long or has too many of them.'),
      'figures_truncated' => new TranslatableMarkup('Not all figures are listed here. Those to check come first.'),
      'figures_unavailable' => new TranslatableMarkup('The figures could not be loaded. Process the document again.'),
      'figures_not_searched' => new TranslatableMarkup('Nobody has looked for figures in this document yet. Process it again.'),
      'domain_unsupported' => new TranslatableMarkup('Nobody has defined yet which figures to look for in this domain.'),
      'decisions_refused' => new TranslatableMarkup('The engine refused what people decided about figures. Nothing is lost. Tell an administrator, and process the document again after that.'),
      'decisions_lost' => new TranslatableMarkup('Some decisions about figures were lost, because the document was read again. Please check the figures.'),
      default => new TranslatableMarkup('Something else to check: @code', ['@code' => $code]),
    };
  }

}
