<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use App\Models\Ticket;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;
use Illuminate\Support\Facades\Log;

/**
 * The downloadable copy of one of the player's tickets (PDF, A4). Everything on it comes from the same projection the
 * My Tickets Center shows (PlayerTicketCenterService::row), so the file and the page can never disagree. It carries the
 * signed QR of the ticket (TicketQrVerificationService::attest), valid for config('ticket_verification.qr_download_ttl_days').
 * The QR is drawn by mPDF's <barcode type="QR">, which needs the mpdf/qrcode package (composer require mpdf/qrcode); without
 * it the PDF is still produced, with the ticket reference and a note instead of the code, and a warning is logged.
 * Fonts and the temp directory follow config/legal_pdf.php (Sarabun covers Thai and Latin); without that family the
 * built-in DejaVu face is used so a ticket can always be downloaded.
 */
final class TicketPdfService
{
    private readonly PlayerTicketCenterService $center;

    public function __construct(?PlayerTicketCenterService $center = null)
    {
        $this->center = $center ?? PlayerTicketCenterService::wired();
    }

    /**
     * @return array{filename: string, bytes: string}
     */
    public function render(Ticket $ticket): array
    {
        $row = $this->center->row($ticket, true);
        $days = max(1, (int) config('ticket_verification.qr_download_ttl_days', 30));
        $qrJson = $this->center->qrPayloadFor($ticket, $days * 86400);

        $font = $this->fontFamily();
        $mpdf = new Mpdf($this->mpdfConfig($font));
        $mpdf->SetTitle('Ticket '.(string) $ticket->ticket_number);
        $mpdf->SetCreator((string) config('app.name'));
        $mpdf->WriteHTML($this->html($row, $qrJson, $days, $font));

        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $ticket->ticket_number) ?: 'ticket';

        return ['filename' => 'ticket-'.$safe.'.pdf', 'bytes' => $mpdf->Output('', 'S')];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function html(array $row, ?string $qrJson, int $days, string $font): string
    {
        $cur = (string) ($row['currency'] ?? '');
        $money = static fn (string $v): string => trim($cur.' '.$v);
        $when = static fn (?string $iso): string => $iso === null || $iso === ''
            ? '-'
            : \Illuminate\Support\Carbon::parse($iso)->timezone((string) config('app.timezone'))->format('d M Y H:i');

        $rows = [
            'Ticket number' => (string) $row['id'],
            'Game' => (string) ($row['game'] ?? ''),
            'Draw' => $when($row['drawAt'] ?? null),
            'Purchased' => $when($row['purchasedAt'] ?? null),
            'Price' => $money((string) ($row['price'] ?? '0.00')),
            'Status' => (string) ($row['status'] ?? ''),
            'Prize' => $money((string) ($row['prize'] ?? '0.00')),
        ];

        $h = '<html><body style="font-family:'.$font.';color:#111;font-size:11pt">';
        $h .= '<h1 style="font-size:20pt;margin:0 0 4mm 0">'.e((string) config('app.name')).' &mdash; Ticket</h1>';
        $h .= '<table width="100%" cellpadding="5" style="border-collapse:collapse">';
        foreach ($rows as $label => $value) {
            $h .= '<tr><td width="35%" style="border-bottom:0.3mm solid #ccc;color:#555">'.e($label).'</td>'
                .'<td style="border-bottom:0.3mm solid #ccc"><b>'.e($value).'</b></td></tr>';
        }
        $h .= '</table>';

        $numbers = is_array($row['numbers'] ?? null) ? $row['numbers'] : [];
        if ($numbers !== []) {
            $h .= '<h2 style="font-size:13pt;margin:6mm 0 2mm 0">Your numbers</h2><table cellpadding="4" style="border-collapse:collapse">';
            foreach ($numbers as $n) {
                $h .= '<tr><td style="border:0.3mm solid #ccc;color:#555">'.e((string) ($n['market'] ?? '')).'</td>'
                    .'<td style="border:0.3mm solid #ccc"><b>'.e((string) ($n['number'] ?? '')).'</b></td></tr>';
            }
            $h .= '</table>';
        }

        if ($qrJson !== null) {
            $h .= '<h2 style="font-size:13pt;margin:8mm 0 2mm 0">Verify this ticket</h2>';
            if (class_exists(\Mpdf\QrCode\QrCode::class)) {
                $h .= '<barcode code="'.htmlspecialchars($qrJson, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'" type="QR" error="M" size="1.6" disableborder="1" />'
                    .'<p style="font-size:9pt;color:#555">Scan with the Ticket Verification page. This code is valid for '.$days.' days from '
                    .e($when(now()->toIso8601String())).' and can be verified once.</p>';
            } else {
                Log::warning('Ticket PDF produced without a QR: install the mpdf/qrcode package (composer require mpdf/qrcode).');
                $h .= '<p style="font-size:10pt;color:#555">Verify this ticket on the Ticket Verification page with the ticket number above.</p>';
            }
        }

        return $h.'</body></html>';
    }

    private function fontFamily(): string
    {
        $family = (string) config('legal_pdf.default_font', 'sarabun');
        $def = ((array) config('legal_pdf.fonts', []))[$family] ?? null;
        if (is_array($def)) {
            $dir = rtrim((string) config('legal_pdf.font_dir', resource_path('fonts')), '/').'/'.(string) ($def['folder'] ?? '');
            $regular = (string) (((array) ($def['files'] ?? []))['R'] ?? '');
            if ($regular !== '' && is_file($dir.'/'.$regular)) {
                return $family;
            }
        }

        return 'dejavusanscondensed';
    }

    /**
     * @return array<string, mixed>
     */
    private function mpdfConfig(string $fontFamily): array
    {
        $defaultConfig = (new ConfigVariables)->getDefaults();
        $defaultFontConfig = (new FontVariables)->getDefaults();
        $fontDir = rtrim((string) config('legal_pdf.font_dir', resource_path('fonts')), '/');
        $fontData = $defaultFontConfig['fontdata'];
        $fontDirectories = $defaultConfig['fontDir'];

        foreach ((array) config('legal_pdf.fonts', []) as $family => $definition) {
            if (! is_array($definition)) {
                continue;
            }
            $fontData[(string) $family] = ((array) ($definition['files'] ?? [])) + [
                'useOTL' => (int) ($definition['use_otl'] ?? 0),
                'useKashida' => (int) ($definition['use_kashida'] ?? 0),
            ];
            if ((string) ($definition['folder'] ?? '') !== '') {
                $fontDirectories[] = $fontDir.'/'.$definition['folder'];
            }
        }

        $temp = (string) config('legal_pdf.temp_path', storage_path('app/private/mpdf'));
        if (! is_dir($temp)) {
            @mkdir($temp, 0775, true);
        }

        return [
            'mode' => 'utf-8',
            'format' => 'A4',
            'orientation' => 'P',
            'margin_top' => 18, 'margin_bottom' => 18, 'margin_left' => 16, 'margin_right' => 16,
            'tempDir' => $temp,
            'fontDir' => array_values(array_unique($fontDirectories)),
            'fontdata' => $fontData,
            'default_font' => $fontFamily,
            'autoScriptToLang' => false,
            'autoVietnamese' => false,
            'autoArabic' => false,
        ];
    }
}
