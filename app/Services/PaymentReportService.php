<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

class PaymentReportService
{
    /**
     * Build the PhpSpreadsheet instance with all sheets and formatting.
     *
     * @param array $payments List of payment records with joined relations
     * @param array $filters  Applied filter parameters
     * @return Spreadsheet
     */
    public function generate(array $payments, array $filters = []): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('USTP Alumni Tracer System')
            ->setLastModifiedBy('Head Admin')
            ->setTitle('Payment Transactions Report')
            ->setSubject('Financial Payment Records')
            ->setDescription('Official Payment Transactions Report generated from USTP Alumni Tracer System.')
            ->setKeywords('payment alumni tracer report financial transactions');

        // Build Payment Transactions Sheet
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Payment Transactions');
        $this->buildTransactionsSheet($sheet1, $payments, $filters);

        return $spreadsheet;
    }

    /**
     * Build and format the primary transactions worksheet separated by College.
     */
    private function buildTransactionsSheet($sheet, array $payments, array $filters): void
    {
        // 1. Report Header (Columns A to E)
        $sheet->setCellValue('A1', 'UNIVERSITY OF SCIENCE AND TECHNOLOGY OF SOUTHERN PHILIPPINES');
        $sheet->mergeCells('A1:E1');
        $sheet->getStyle('A1')->getFont()->setSize(12)->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF1E3A8A'));
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->setCellValue('A2', 'Payment Transactions Report');
        $sheet->mergeCells('A2:E2');
        $sheet->getStyle('A2')->getFont()->setSize(15)->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF0F172A'));
        $sheet->getStyle('A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Reporting period text
        $dateFrom = !empty($filters['date_from']) ? trim((string) $filters['date_from']) : null;
        $dateTo = !empty($filters['date_to']) ? trim((string) $filters['date_to']) : null;
        if ($dateFrom && $dateTo) {
            $periodText = "Reporting Period: {$dateFrom} to {$dateTo}";
        } elseif ($dateFrom) {
            $periodText = "Reporting Period: From {$dateFrom}";
        } elseif ($dateTo) {
            $periodText = "Reporting Period: Until {$dateTo}";
        } else {
            $periodText = "Reporting Period: All Available Records";
        }

        $sheet->setCellValue('A3', $periodText);
        $sheet->mergeCells('A3:E3');
        $sheet->getStyle('A3')->getFont()->setSize(10.5)->setItalic(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF475569'));
        $sheet->getStyle('A3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $generatedAt = date('F d, Y h:i:s A');
        $sheet->setCellValue('A4', "Generated on: {$generatedAt} | USTP Alumni Tracer System");
        $sheet->mergeCells('A4:E4');
        $sheet->getStyle('A4')->getFont()->setSize(9.5)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF64748B'));
        $sheet->getStyle('A4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getRowDimension(2)->setRowHeight(24);
        $sheet->getRowDimension(3)->setRowHeight(18);
        $sheet->getRowDimension(4)->setRowHeight(16);
        $sheet->getRowDimension(5)->setRowHeight(12);

        // 2. Group payments by College
        $paymentsByCollege = [];
        foreach ($payments as $p) {
            $collegeName = trim((string) ($p['college_name'] ?? ''));
            if ($collegeName === '') {
                $collegeName = 'Unassigned / General';
            }
            $paymentsByCollege[$collegeName][] = $p;
        }
        ksort($paymentsByCollege);

        $tableHeaderStyle = [
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
                'size' => 10.5,
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '1E3A8A'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '0F172A'],
                ],
            ],
        ];

        $collegeTitleStyle = [
            'font' => [
                'bold' => true,
                'color' => ['rgb' => '0F172A'],
                'size' => 11.5,
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'E2E8F0'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_LEFT,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'CBD5E1'],
                ],
            ],
        ];

        $currencyFormat = '"₱"#,##0.00';
        $currentRow = 6;
        $grandTotalAmount = 0.00;

        // 3. Render a separate table for each College
        foreach ($paymentsByCollege as $collegeName => $collegePayments) {
            // College Header Banner
            $sheet->setCellValueExplicit("A{$currentRow}", ExportSanitizer::neutralizeFormula(strtoupper($collegeName)), DataType::TYPE_STRING);
            $sheet->mergeCells("A{$currentRow}:E{$currentRow}");
            $sheet->getStyle("A{$currentRow}:E{$currentRow}")->applyFromArray($collegeTitleStyle);
            $sheet->getRowDimension($currentRow)->setRowHeight(24);
            $currentRow++;

            // Table Header Row
            $sheet->setCellValue("A{$currentRow}", 'Alumni ID');
            $sheet->setCellValue("B{$currentRow}", 'Full Name');
            $sheet->setCellValue("C{$currentRow}", 'Payment Purpose');
            $sheet->setCellValue("D{$currentRow}", 'Payment Method');
            $sheet->setCellValue("E{$currentRow}", 'Amount');
            $sheet->getStyle("A{$currentRow}:E{$currentRow}")->applyFromArray($tableHeaderStyle);
            $sheet->getRowDimension($currentRow)->setRowHeight(24);
            $currentRow++;

            $dataStartRow = $currentRow;
            $collegeSubtotal = 0.00;

            foreach ($collegePayments as $idx => $p) {
                $amountVal = (float) ($p['amount'] ?? 0.00);
                $collegeSubtotal += $amountVal;
                $grandTotalAmount += $amountVal;

                // 1. Alumni ID
                $studentNumber = trim((string) ($p['student_number'] ?? ''));
                $alumniId = trim((string) ($p['alumni_id'] ?? ''));
                $idDisplay = $studentNumber !== '' ? $studentNumber : ($alumniId !== '' ? $alumniId : 'N/A');
                $sheet->setCellValueExplicit("A{$currentRow}", ExportSanitizer::neutralizeFormula($idDisplay), DataType::TYPE_STRING);

                // 2. Full Name
                $payerName = trim((string) ($p['payer_name'] ?? ''));
                $sheet->setCellValueExplicit("B{$currentRow}", ExportSanitizer::neutralizeFormula($payerName !== '' ? $payerName : 'N/A'), DataType::TYPE_STRING);

                // 3. Payment Purpose
                $paymentPurpose = !empty($p['payment_purpose_name'])
                    ? $p['payment_purpose_name']
                    : $this->formatPaymentType((string) ($p['payment_type'] ?? ''));
                $sheet->setCellValueExplicit("C{$currentRow}", ExportSanitizer::neutralizeFormula($paymentPurpose), DataType::TYPE_STRING);

                // 4. Payment Method
                $paymentMethod = $this->formatPaymentMethod((string) ($p['payment_method'] ?? ''));
                $sheet->setCellValueExplicit("D{$currentRow}", ExportSanitizer::neutralizeFormula($paymentMethod), DataType::TYPE_STRING);

                // 5. Amount
                $sheet->setCellValue("E{$currentRow}", $amountVal);
                $sheet->getStyle("E{$currentRow}")->getNumberFormat()->setFormatCode($currencyFormat);

                // Zebra striping within each college table
                if ($idx % 2 === 1) {
                    $sheet->getStyle("A{$currentRow}:E{$currentRow}")
                        ->getFill()
                        ->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()
                        ->setRGB('F8FAFC');
                }

                $sheet->getRowDimension($currentRow)->setRowHeight(20);
                $currentRow++;
            }

            $dataEndRow = $currentRow - 1;
            if ($dataEndRow >= $dataStartRow) {
                $sheet->getStyle("A{$dataStartRow}:E{$dataEndRow}")
                    ->getBorders()
                    ->getAllBorders()
                    ->setBorderStyle(Border::BORDER_THIN)
                    ->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFE2E8F0'));

                $sheet->getStyle("A{$dataStartRow}:A{$dataEndRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("B{$dataStartRow}:C{$dataEndRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                $sheet->getStyle("D{$dataStartRow}:D{$dataEndRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("E{$dataStartRow}:E{$dataEndRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                $sheet->getStyle("A{$dataStartRow}:E{$dataEndRow}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
            }

            // College Subtotal Row
            $sheet->setCellValueExplicit("A{$currentRow}", ExportSanitizer::neutralizeFormula("Total ({$collegeName})"), DataType::TYPE_STRING);
            $sheet->mergeCells("A{$currentRow}:D{$currentRow}");
            $sheet->setCellValue("E{$currentRow}", $collegeSubtotal);
            $sheet->getStyle("E{$currentRow}")->getNumberFormat()->setFormatCode($currencyFormat);
            $sheet->getStyle("A{$currentRow}:E{$currentRow}")->applyFromArray([
                'font' => [
                    'bold' => true,
                    'color' => ['rgb' => '0F172A'],
                    'size' => 10,
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => 'F1F5F9'],
                ],
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['rgb' => 'CBD5E1'],
                    ],
                ],
            ]);
            $sheet->getStyle("A{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getStyle("E{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getRowDimension($currentRow)->setRowHeight(21);
            $currentRow++;

            // Blank separator row between college tables
            $sheet->getRowDimension($currentRow)->setRowHeight(14);
            $currentRow++;
        }

        // Grand Total Row at the bottom if there are records
        if (!empty($paymentsByCollege)) {
            $sheet->setCellValue("A{$currentRow}", 'GRAND TOTAL');
            $sheet->mergeCells("A{$currentRow}:D{$currentRow}");
            $sheet->setCellValue("E{$currentRow}", $grandTotalAmount);
            $sheet->getStyle("E{$currentRow}")->getNumberFormat()->setFormatCode($currencyFormat);
            $sheet->getStyle("A{$currentRow}:E{$currentRow}")->applyFromArray([
                'font' => [
                    'bold' => true,
                    'color' => ['rgb' => '15803D'],
                    'size' => 11,
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => 'F0FDF4'],
                ],
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_MEDIUM,
                        'color' => ['rgb' => '16A34A'],
                    ],
                ],
            ]);
            $sheet->getStyle("A{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getStyle("E{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getRowDimension($currentRow)->setRowHeight(24);
        }

        // 4. Column Widths (A to E)
        $columnWidths = [
            'A' => 22, // Alumni ID
            'B' => 30, // Full Name
            'C' => 28, // Payment Purpose
            'D' => 22, // Payment Method
            'E' => 20, // Amount
        ];

        foreach ($columnWidths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
    }

    /**
     * Format payment type into user-friendly title.
     */
    private function formatPaymentType(string $type): string
    {
        $map = [
            'alumni_id'       => 'Alumni ID Card',
            'event_fee'       => 'Event Registration',
            'membership'      => 'Membership Dues',
            'graduation_fee'  => 'Graduation Fee',
            'donation'        => 'Donation / Endowment',
            'document_cert'   => 'Documents & Certifications',
            'other'           => 'Other Fee',
        ];

        return $map[$type] ?? ucwords(str_replace('_', ' ', $type ?: 'General Fee'));
    }

    /**
     * Format payment method nicely.
     */
    private function formatPaymentMethod(string $method): string
    {
        $map = [
            'cash'             => 'Cash',
            'gcash'            => 'GCash',
            'maya'             => 'Maya',
            'bank_transfer'    => 'Bank Transfer',
            'online_portal'    => 'Online Portal',
            'over_the_counter' => 'Over-the-Counter',
        ];

        return $map[$method] ?? ucwords(str_replace('_', ' ', $method ?: 'Cash'));
    }

    /**
     * Generate sanitized filename according to specifications.
     */
    public function generateFilename(array $filters = []): string
    {
        $dateFrom = !empty($filters['date_from']) ? preg_replace('/[^0-9\-]/', '', (string) $filters['date_from']) : '';
        $dateTo = !empty($filters['date_to']) ? preg_replace('/[^0-9\-]/', '', (string) $filters['date_to']) : '';

        if ($dateFrom !== '' && $dateTo !== '') {
            return "Payment_Report_{$dateFrom}_to_{$dateTo}.xlsx";
        }

        return 'Payment_Report_' . date('Y-m-d_H-i-s') . '.xlsx';
    }
}
