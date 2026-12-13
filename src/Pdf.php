<?php
declare(strict_types=1);

namespace Algoria\Factures;

use Fpdf\Fpdf;
use Sprain\SwissQrBill\PaymentPart\Output\FpdfOutput\FpdfOutput;
use Sprain\SwissQrBill\PaymentPart\Output\DisplayOptions;

final class Pdf extends Fpdf
{
    // Some hosts expose allow_url_fopen but disable PHP's data stream wrapper.
    // Decode embedded PNGs in memory; this also keeps customer logos off disk.
    protected function _parsepng($file)
    {
        $prefix = 'data:image/png;base64,';
        if (!str_starts_with($file, $prefix)) return parent::_parsepng($file);

        $png = base64_decode(substr($file, strlen($prefix)), true);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- FPDF requires a stream resource. This stream exists entirely in memory.
        $stream = fopen('php://memory', 'w+b');
        if ($png === false || !$stream) throw new \RuntimeException('Image PNG illisible.');
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- FPDF requires a stream resource. This stream exists entirely in memory.
            fwrite($stream, $png);
            rewind($stream);
            return $this->_parsepngstream($stream, 'image incorporée');
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- FPDF requires a stream resource. This stream exists entirely in memory.
            fclose($stream);
        }
    }

    public function MemImage(string $data, float $x, float $y, float $w, float $h): void
    {
        $this->Image('data:image/png;base64,'.base64_encode($data), $x, $y, $w, $h, 'png');
    }

    private array $design;
    private array $accent;
    private array $widths;
    private ?array $imported;
    private float $tableX = self::LEFT;
    private float $tableWidth = self::WIDTH;
    private const LEFT = 15;
    private const WIDTH = 180;

    private function __construct(array $design)
    {
        parent::__construct('P','mm','A4');
        $this->design = $design;
        $this->accent = array_map('hexdec', str_split(substr($design['color'], 1), 2));
        $this->widths = ['qty'=>28, 'price'=>32, 'amount'=>36];
        $this->widths['label'] = self::WIDTH - array_sum(array_intersect_key($this->widths, array_flip($design['columns'])));
        $extra = array_diff($design['columns'], array_keys(Invoice::COLUMNS));
        if ($extra) {
            $weights = ['qty'=>0.8, 'price'=>1.05, 'amount'=>1.15, 'label'=>2.5];
            $sum = array_sum(array_intersect_key($weights, array_flip($design['columns']))) + count($extra);
            foreach ($design['columns'] as $key) $this->widths[$key] = self::WIDTH * ($weights[$key] ?? 1) / $sum;
        }
        $this->imported = $design['imported'] ?? null;
        if ($this->imported !== null) {
            $columns = $this->imported['columns'];
            $this->tableX = $this->imported['left'];
            $this->tableWidth = $this->imported['right'] - $this->tableX;
            foreach ($columns as $i=>$column) {
                $end = $columns[$i+1]['x'] ?? $this->imported['right'];
                $this->widths[$column['key']] = $end - ($i ? $column['x'] : $this->tableX);
            }
        }
        $this->SetMargins(self::LEFT, 12, self::LEFT);
        $this->SetAutoPageBreak(false);
        $this->SetLineWidth(0.2);
        $this->SetCreator('QR-factures suisses');
    }

    private function encoded(string $s): string
    {
        return mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
    }

    private function font(float $size, bool $bold = false): void
    {
        $this->SetFont($this->design['font'], $bold ? 'B' : '', $size);
    }

    // FPDF measures core fonts in bytes. Split overlong words as well as sentences.
    private function lines(string $text, float $width): array
    {
        $lines = [];
        $line = '';
        foreach (explode(' ', $this->encoded($text)) as $word) {
            if ($line !== '' && $this->GetStringWidth($line.' '.$word) > $width) {
                $lines[] = $line; $line = '';
            }
            foreach (str_split($word) as $i => $character) {
                $prefix = ($i === 0 && $line !== '') ? ' ' : '';
                if ($this->GetStringWidth($line.$prefix.$character) > $width && $line !== '') {
                    $lines[] = $line; $line = ''; $prefix = '';
                }
                $line .= $prefix.$character;
            }
        }
        $lines[] = $line;
        return $lines;
    }

    private function block(string $text, float $x, float $y, float $width, float $step): float
    {
        foreach ($this->lines($text, $width-2) as $line) {
            $this->SetXY($x,$y); $this->Cell($width,$step,$line); $y += $step;
        }
        return $y;
    }

    private function addressBlock(array $address, float $x, float $y): float
    {
        $this->font(11, true);
        $y = $this->block($address['name'], $x,$y,82,5.5);
        $this->font(9);
        $y = $this->block(trim($address['street'].' '.$address['house']),$x,$y+1,82,4.5);
        $postal = $address['zip'] !== '' ? $address['country'].'-'.$address['zip'] : '';
        return $this->block(trim($postal.' '.$address['city']),$x,$y,82,4.5);
    }

    private static function rgb(string $hex): array
    {
        return array_map('hexdec', str_split(substr($hex, 1), 2));
    }

    private function importedHeading(array $invoice, string $number): float
    {
        $layout = $this->imported;
        $this->MemImage(base64_decode($this->design['logo'], true), 0, 0, 210, $layout['tableY']);
        $fields = $layout['fields'];
        uasort($fields, static fn($a,$b) => $a['y'] <=> $b['y']);
        $occupied = [];
        $continuations = [];
        $tableStart = $layout['tableY'];
        foreach ($fields as $key=>$f) {
            $this->font($f['size'], $f['bold']);
            $content = match ($key) {
                'date' => [$invoice['date'] === '' ? 'Date à compléter' : implode('.',array_reverse(explode('-',$invoice['date'])))],
                'number' => [$number],
                'subject', 'intro' => [$invoice[$key] ?? ''],
                default => $this->importedAddress($invoice[$key], $f['address'])
            };
            $lines = [];
            foreach ($content as $part) {
                if ($part !== '') array_push($lines, ...$this->lines($part, $f['w']-2));
            }
            if (!$lines) continue;
            // A long recipient or invoice number may grow into the next editable field.
            $y = $f['y'];
            foreach ($occupied as [$left,$right,$bottom]) {
                if ($left < $f['x']+$f['w'] && $right > $f['x']) $y = max($y, $bottom);
            }
            $step = $f['size'] * 0.35278 * 1.16;
            $this->SetTextColor(...self::rgb($f['color']));
            $capacity = max(0, (int)floor((270-$y)/$step));
            foreach (array_slice($lines, 0, $capacity) as $line) {
                $this->importedFieldLine($f,$line,$y,$step);
                $y += $step;
            }
            if (count($lines) > $capacity) $continuations[] = [$f, array_slice($lines,$capacity), $step];
            $occupied[] = [$f['x'], $f['x']+$f['w'], $y];
            $tableStart = max($tableStart, $y+1);
        }
        // Only exceptionally narrow boxes can overflow an entire page.
        if ($continuations) {
            $this->AddPage(); $y=15;
            foreach ($continuations as [$f,$lines,$step]) {
                $this->font($f['size'],$f['bold']); $this->SetTextColor(...self::rgb($f['color']));
                foreach ($lines as $line) {
                    if ($y+$step>272) { $this->AddPage(); $y=15; }
                    $this->importedFieldLine($f,$line,$y,$step); $y+=$step;
                }
            }
            $tableStart=$y+3;
        }
        return $tableStart;
    }

    private function importedFieldLine(array $field, string $line, float $top, float $step): void
    {
        // The detected positions already refer to the printed text, without FPDF's cell margins.
        $x=$field['x'];
        if ($field['align']==='R') $x+=$field['w']-$this->GetStringWidth($line);
        $this->Text($x,$top+0.5*$step+0.3*$this->FontSize,$line);
    }

    private function importedAddress(array $address, bool $full): array
    {
        if (!$full) return [$address['name']];
        $postal = $address['zip'] !== '' ? $address['country'].'-'.$address['zip'] : '';
        return [$address['name'], trim($address['street'].' '.$address['house']), trim($postal.' '.$address['city']),
            empty($address['vat_id']) ? '' : 'N° TVA '.$address['vat_id']];
    }

    private function heading(array $invoice, string $number): float
    {
        $s = $this->design; $y = 13;
        $titleX = self::LEFT;
        $titleWidth = self::WIDTH;
        $logoBottom = $y;
        if ($s['logo'] !== '') {
            $img = base64_decode($s['logo'], true);
            [$w,$h] = getimagesizefromstring($img);
            $modern = isset($s['logo_side']);
            $scale = $modern ? $s['logo_w']/max($w,$h) : min($s['logo_w']/$w, 22/$h);
            $lw = $w*$scale; $lh = $h*$scale;
            $right = self::LEFT + self::WIDTH;
            $inline = ($s['logo_layout'] ?? 'above') === 'inline';
            $x = self::LEFT + (self::WIDTH-$lw)*$s['logo_x']/100;
            if ($modern) {
                if ($inline) $x = $s['logo_side'] === 'left' ? self::LEFT : $right-$lw;
                $x += $s['logo_offset'];
                // Retain a visible portion of the logo and enough room to wrap the heading.
                $x = max(-$lw/2, min($this->GetPageWidth()-$lw/2, $x));
                if ($inline && $s['logo_side'] === 'left') $x = min($x,$right-40-$lw);
                if ($inline && $s['logo_side'] === 'right') $x = max($x,self::LEFT+40);
            }
            $this->MemImage($img,$x,$y+$s['logo_y'],$lw,$lh);
            $logoBottom = $y+$s['logo_y']+$lh;
            if ($inline) {
                $logoOnLeft = $modern ? $s['logo_side'] === 'left' : $right-$x-$lw > $x-self::LEFT;
                if ($logoOnLeft) {
                    $titleX = max(self::LEFT,$x+$lw+5);
                    $titleWidth = $right-$titleX;
                } else {
                    $titleWidth = $x-self::LEFT-5;
                }
                $y += $s['logo_y']+max(0,($lh-16)/2);
            } else {
                $y = $logoBottom+4;
            }
        }
        $this->SetTextColor(...$this->accent); $this->font(22,true);
        $y = $this->block($s['title'],$titleX,$y,$titleWidth,10);
        $this->font(10); $this->SetTextColor(49,57,60);
        $date = $invoice['date'] === '' ? 'Date à compléter' : implode('.', array_reverse(explode('-',$invoice['date'])));
        $y = $this->block($number.'   /   '.$date,$titleX,$y+1,$titleWidth,5);
        $y = max($y,$logoBottom)+7;
        // Reprints of v1.0 documents retain the address captions of their saved layout.
        if (!isset($s['logo_layout'])) {
            $this->font(8,true); $this->SetTextColor(75,83,85);
            $this->block('Émetteur', self::LEFT,$y,82,4); $this->block('Facturé à',110,$y,82,4);
            $y += 6;
        }
        $this->SetTextColor(27,36,39);
        $left = $this->addressBlock($invoice['issuer'],self::LEFT,$y);
        if ($invoice['issuer']['vat_id'] !== '') $left = $this->block('N° TVA '.$invoice['issuer']['vat_id'],self::LEFT,$left,82,5);
        $right = $this->addressBlock($invoice['client'],110,$y);
        return max($left,$right)+8;
    }

    private function tableRow(array $cells, float $y, bool $header, int $index): float
    {
        $s=$this->design;
        $layout=$this->imported;
        $size=$header ? ($layout['headerSize'] ?? 9) : ($layout['rowSize'] ?? 10);
        $this->font($size,$header);
        $pad=$layout ? 1.0 : ['compact'=>1.3,'normal'=>2.2,'aere'=>3.5][$s['density']];
        $step=$layout ? $size*0.35278*1.22 : 4.4;
        $minHeight=$layout && !$header ? $layout['rowHeight'] : 0.0;
        $cellsByLine=[]; $count=1;
        foreach ($s['columns'] as $key) {
            $offsetX=$layout && $key===$layout['columns'][0]['key'] ? $layout['columns'][0]['x']-$this->tableX : 0;
            $cellsByLine[$key]=$this->lines($cells[$key],$this->widths[$key]-($layout ? 2+$offsetX : 5));
            $count=max($count,count($cellsByLine[$key]));
        }
        $height=max($minHeight, $count*$step+2*$pad);
        if ($y+$height>272 && ($header || !$layout || $height<230 || $y+2*$pad+$step>272)) {
            $this->AddPage();
            $y=$header ? 15 : $this->tableRow($s['labels'],15,true,0);
        }
        $offset=0;
        do {
            // Very long descriptions in narrow imported columns may span several pages.
            $take=min($count-$offset, max(1,(int)floor((272-$y-2*$pad)/$step)));
            $height=max($minHeight,$take*$step+2*$pad);
            $this->font($size,$header);
            if ($header) {
                if ($layout) {
                    $this->SetFillColor(...self::rgb($layout['headerFill']));
                    $this->SetTextColor(...self::rgb($layout['headerColor']));
                } else {
                    $this->SetFillColor(...$this->accent);
                    $channel=fn($v) => $v/255 <= 0.04045 ? $v/255/12.92 : (($v/255+0.055)/1.055)**2.4;
                    [$r,$g,$b]=array_map($channel,$this->accent);
                    $this->SetTextColor(0.2126*$r+0.7152*$g+0.0722*$b > .179 ? 0 : 255);
                }
                $this->Rect($this->tableX,$y,$this->tableWidth,$height,'F');
            } else {
                $this->SetTextColor(27,36,39);
                if ($s['style']==='bandes' && $index%2===1) {
                    $this->SetFillColor(243,246,245); $this->Rect($this->tableX,$y,$this->tableWidth,$height,'F');
                }
            }
            $this->SetDrawColor(203,211,209);
            $x=$this->tableX;
            foreach ($s['columns'] as $key) {
                $width=$this->widths[$key]; $cy=$y+$pad;
                if ($s['style']==='grille' && !$header) $this->Rect($x,$y,$width,$height);
                foreach (array_slice($cellsByLine[$key],$offset,$take) as $line) {
                    $offsetX=$layout && $key===$layout['columns'][0]['key'] ? $layout['columns'][0]['x']-$this->tableX : 0;
                    $inset=$layout ? 0 : 1;
                    $this->SetXY($x+$inset+$offsetX,$cy);
                    $this->Cell($width-2*$inset-$offsetX,$step,$line,0,0,in_array($key,['qty','price','amount'],true) ? 'R' : 'L');
                    $cy+=$step;
                }
                $x+=$width;
            }
            $y+=$height;
            if (($layout && $header) || (!$header && $s['style']==='lignes')) $this->Line($this->tableX,$y,$this->tableX+$this->tableWidth,$y);
            $offset+=$take;
            if ($offset<$count) {
                $this->AddPage();
                $y=$header ? 15 : $this->tableRow($s['labels'],15,true,0);
            }
        } while ($offset<$count);
        return $y;
    }

    private function importedSum(string $label, int $sum, bool $total, float $y): float
    {
        $amount='CHF '.Invoice::money($sum);
        $size=$total ? $this->imported['totalSize'] : $this->imported['rowSize'];
        $right=$this->imported['right'];
        // Use the full sheet width if necessary to keep even a large total together.
        $this->font($size,$total);
        while ($size>5 && $this->GetStringWidth($amount)+2>$right) $this->font(--$size,$total);
        $this->SetTextColor(...($total ? $this->accent : [45,52,55]));
        $amountWidth=$this->GetStringWidth($amount)+3;
        $labelWidth=max(12,min($this->tableWidth-$amountWidth-2,$this->GetStringWidth($this->encoded($label))+3));
        $lines=$this->lines($label,$labelWidth-2);
        $stacked=$labelWidth+$amountWidth>$this->tableWidth || count($lines)>2;
        if ($stacked) { $labelWidth=$this->tableWidth; $lines=$this->lines($label,$labelWidth-2); }
        $step=$size*0.35278*1.25;
        $height=(count($lines)+($stacked ? 1 : 0))*$step;
        if ($y+$height>272) { $this->AddPage(); $y=15; }
        $top=$y;
        foreach ($lines as $line) {
            $this->SetXY($right-$labelWidth-($stacked ? 0 : $amountWidth+2),$y);
            $this->Cell($labelWidth,$step,$line,0,0,'R'); $y+=$step;
        }
        $this->SetXY($right-$amountWidth,$stacked ? $y : $top);
        $this->Cell($amountWidth,$step,$amount,0,0,'R');
        return $top+$height+2;
    }

    private function previewPayment(array $invoice): void
    {
        $this->SetDrawColor(150);
        $this->Line(0,192,210,192); $this->Line(62,192,62,297);
        $this->SetTextColor(35); $this->SetFont('Helvetica','B',11);
        $this->block('Récépissé',4,196,55,6);
        $this->block('Section paiement',66,196,125,6);
        $this->SetFont('Helvetica','',9);
        $issuer=$invoice['issuer'];
        $account=trim(implode(' ',str_split($issuer['iban'] ?? '',4)));
        foreach ([[4,54,205,8],[117,86,196,10]] as [$x,$width,$y,$size]) {
            foreach (['Compte / Payable à'=>$issuer,'Payable par'=>$invoice['client']] as $label=>$address) {
                $this->SetFont('Helvetica','B',$size-1);
                $y=$this->block($label,$x,$y,$width,4);
                $this->SetFont('Helvetica','',$size);
                if ($label==='Compte / Payable à' && $account!=='') $y=$this->block($account,$x,$y,$width,4);
                foreach ([$address['name'],trim($address['street'].' '.$address['house']),trim($address['zip'].' '.$address['city'])] as $line) {
                    if ($line!=='') $y=$this->block($line,$x,$y,$width,4);
                }
                $y+=3;
            }
        }
        $this->SetFillColor(244,246,245);
        $this->Rect(67,209.5,46,46,'DF');
        $this->SetFont('Helvetica','',9);
        $this->block('QR de paiement après enregistrement',70,227,40,4);
        foreach ([4,66] as $x) {
            $this->SetFont('Helvetica','B',8); $this->block('Montant',$x,261,54,4);
            $this->SetFont('Helvetica','',10); $this->block('CHF '.Invoice::money($invoice['total']),$x,266,54,5);
        }
    }

    public static function render(array $invoice, int $id, bool $preview = false): string
    {
        $p = new self($invoice['design']); $p->AddPage();
        $number=$preview && !$id && $invoice['number']==='' ? 'Numéro automatique' : Invoice::number($invoice,$id);
        $p->SetTitle($number, true);
        $y=$p->imported ? $p->importedHeading($invoice,$number) : $p->heading($invoice,$number);
        $y=$p->tableRow($p->design['labels'],$y,true,0);
        $showBasis=in_array(true,array_column($invoice['rows'],'included'),true);
        foreach ($invoice['rows'] as $i=>$r) {
            $label=$r['label'];
            if ($invoice['taxes']) $label .= ' (TVA '.Invoice::quantity($r['rate']).' %)';
            $basis=$showBasis ? (!empty($r['included']) ? ' TTC' : ' HT') : '';
            $y=$p->tableRow(['label'=>$label,'qty'=>Invoice::quantity($r['qty']),'price'=>Invoice::money($r['price']).$basis,'amount'=>Invoice::money($r['amount']).$basis]+($r['extra'] ?? []),$y,false,$i);
        }
        $sums=[];
        if ($invoice['taxes']) {
            $sums['Sous-total HT']=$invoice['net'];
            foreach ($invoice['taxes'] as $rate=>$tax) $sums['TVA '.Invoice::quantity((int)$rate).' %']=$tax;
        }
        $sums['Total à payer']=$invoice['total'];
        $y+=4;
        foreach ($sums as $label=>$sum) {
            $total=$label==='Total à payer';
            if ($p->imported) {
                $y=$p->importedSum($total ? $p->imported['totalLabel'] : $label,$sum,$total,$y);
                continue;
            }
            if ($y+10>272) { $p->AddPage(); $y=16; }
            $p->font($total ? 13 : 10,$total);
            $p->SetTextColor(...($total ? $p->accent : [45,52,55]));
            $p->SetXY(79,$y); $p->Cell(62,8,$p->encoded($label),0,0,'R');
            $p->Cell(54,8,'CHF '.Invoice::money($sum),0,0,'R'); $y+=8;
        }
        if ($p->design['note']!=='') {
            $p->font(9); $p->SetTextColor(60,67,70);
            if ($y+21>272) { $p->AddPage(); $y=16; }
            $y=$p->block($p->design['note'],self::LEFT,$y+4,self::WIDTH,5);
        }
        if ($y>182) $p->AddPage();
        if ($preview) {
            $p->previewPayment($invoice);
            return $p->Output('S');
        }
        $out = new FpdfOutput(Invoice::bill($invoice,$id),'fr',$p);
        $out->setDisplayOptions((new DisplayOptions())->setPrintable(false)->setDisplayScissors(false)->setDisplayTextDownArrows(false))->getPaymentPart();
        return $p->Output('S');
    }
}
