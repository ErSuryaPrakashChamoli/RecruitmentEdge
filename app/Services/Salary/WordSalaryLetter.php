<?php

namespace App\Services\Salary;

use PhpOffice\PhpWord\Element\AbstractElement;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\Text;
use PhpOffice\PhpWord\Shared\XMLWriter;
use PhpOffice\PhpWord\TemplateProcessor;

/**
 * A Word offer letter with the salary breakup in it: where its ${salary_breakup} placeholder stands, or on a page of its
 * own at the end.
 */
class WordSalaryLetter extends TemplateProcessor
{
    public const string TITLE = 'Annexure A: Salary breakup';

    private const array TABLE_STYLE = ['borderSize' => 4, 'borderColor' => 'D1D5DB', 'cellMarginLeft' => 80, 'cellMarginRight' => 80, 'cellMarginTop' => 40, 'cellMarginBottom' => 40];

    /**
     * Puts the table where the placeholder is. Word wants a paragraph after a table, also in a cell.
     */
    public function putBreakup(string $placeholder, SalaryBreakup $breakup): void
    {
        while (in_array($placeholder, $this->getVariables(), true) && $this->findContainingXmlBlockForMacro($placeholder) !== false) {
            $this->replaceXmlBlock($placeholder, $this->xml($this->table($breakup)).'<w:p/>');
        }

        // Left over in a header or footer, where a table has no place.
        $this->setValue($placeholder, '');
    }

    /**
     * Adds the table on a page of its own, after everything in the letter.
     */
    public function addBreakupPage(SalaryBreakup $breakup): void
    {
        $page = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>'
            .$this->xml(new Text(self::TITLE, ['bold' => true, 'size' => 13]))
            .'<w:p/>'
            .$this->xml($this->table($breakup))
            .'<w:p/>'
            .implode('', array_map(fn (string $note): string => $this->xml(new Text($note, ['size' => 9, 'color' => '6B7280'])), SalaryBreakupLines::notes($breakup)));

        // The page set-up of the last section closes the body; everything goes before it.
        $end = strrpos($this->tempDocumentMainPart, '<w:sectPr');
        $end = $end !== false && ! str_contains(substr($this->tempDocumentMainPart, $end), '</w:p>') ? $end : strrpos($this->tempDocumentMainPart, '</w:body>');

        $this->tempDocumentMainPart = substr($this->tempDocumentMainPart, 0, (int) $end).$page.substr($this->tempDocumentMainPart, (int) $end);
    }

    private function table(SalaryBreakup $breakup): Table
    {
        $table = new Table(self::TABLE_STYLE);
        $right = ['alignment' => 'end'];

        $table->addRow(null, ['tblHeader' => true, 'cantSplit' => true]);

        foreach (['Component' => [5000, []], 'Per month' => [2000, $right], 'Per year' => [2000, $right]] as $title => [$width, $paragraph]) {
            $table->addCell($width, ['bgColor' => 'F3F4F6'])->addText($title, ['bold' => true, 'size' => 10], $paragraph);
        }

        foreach (SalaryBreakupLines::of($breakup, forCandidate: true) as $line) {
            $table->addRow(null, ['cantSplit' => true]);

            if ($line['kind'] === SalaryBreakupLines::HEADING) {
                $table->addCell(9000, ['gridSpan' => 3])->addText($line['label'], ['size' => 9, 'color' => '6B7280'], ['keepNext' => true]);

                continue;
            }

            $font = ['size' => 10, 'bold' => $line['kind'] !== SalaryBreakupLines::AMOUNT];
            $cell = $line['kind'] === SalaryBreakupLines::RESULT ? ['bgColor' => 'F3F4F6'] : [];
            $label = $table->addCell(5000, $cell);
            $label->addText($line['label'], $font);

            if ($line['note'] !== null) {
                $label->addText($line['note'], ['size' => 8, 'color' => '6B7280']);
            }

            $table->addCell(2000, $cell)->addText($line['monthly'], $font, $right);
            $table->addCell(2000, $cell)->addText($line['yearly'], $font, $right);
        }

        return $table;
    }

    private function xml(AbstractElement $element): string
    {
        $writer = new XMLWriter;
        $class = 'PhpOffice\\PhpWord\\Writer\\Word2007\\Element\\'.class_basename($element);
        (new $class($writer, $element, false))->write();

        return $writer->getData();
    }
}
