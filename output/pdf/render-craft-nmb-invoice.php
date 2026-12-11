<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';

$directory = __DIR__;
$config = json_decode(file_get_contents($directory.'/craft-to-nmb-invoice-config.json'), true, 512, JSON_THROW_ON_ERROR);
$html = file_get_contents($directory.'/craft-to-nmb-invoice-template.html');

$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$get = static function (array $data, string $path) {
    foreach (explode('.', $path) as $key) {
        if (!is_array($data) || !array_key_exists($key, $data)) {
            return '[Missing: '.$path.']';
        }
        $data = $data[$key];
    }

    return $data;
};

$rows = '';
foreach (($config['items'] ?? []) as $item) {
    $rows .= '<tr><td class="line-description">'.$escape($item['description'] ?? '').'</td>'
        .'<td class="quantity">'.$escape($item['quantity'] ?? '').'</td>'
        .'<td class="number">'.$escape($item['amount'] ?? '').'</td></tr>'.PHP_EOL;
}

$html = str_replace('{{items_rows}}', $rows, $html);
$html = preg_replace_callback('/\{\{([a-z_]+\.[a-z_]+)\}\}/i', static function (array $matches) use ($config, $get, $escape): string {
    return $escape($get($config, $matches[1]));
}, $html);

$logo = base64_encode(file_get_contents($directory.'/craft-silicon.png'));
$html = str_replace('src="craft-silicon.png"', 'src="data:image/png;base64,'.$logo.'"', $html);

$pdf = new Dompdf\Dompdf();
$pdf->setPaper('letter');
$pdf->loadHtml($html, 'UTF-8');
$pdf->render();
file_put_contents($directory.'/craft-to-nmb-invoice-template.pdf', $pdf->output());
