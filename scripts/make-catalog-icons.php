<?php
/**
 * Draws the 192 x 192 tiles of services that have no project mark (website/public/assets/img/services/<slug>.png): the site's
 * violet-blue gradient with a white line glyph, or the software's initials. Run from the repository root:
 *     php scripts/make-catalog-icons.php            (draws the tiles that do not exist yet)
 *     php scripts/make-catalog-icons.php --force    (draws all of them again)
 * Needs the GD extension with FreeType.
 */
declare(strict_types=1);

const S = 4;            // supersampling
const T = 192 * S;      // canvas
$dir = dirname(__DIR__) . '/website/public/assets/img/services/';
$font = '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf';
if (!is_file($font)) {
    $font = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
}
$force = in_array('--force', $argv, true);

$pal = ['security' => [0x7753ff, 0x5485ff], 'mail' => [0x836efe, 0xb881fc], 'cert' => [0x5d66ff, 0x4379ff], 'tool' => [0x6e60ff, 0x5485ff], 'web' => [0x665fff, 0x4379ff]];

/** slug => [palette, glyph or "text:XX"] */
$tiles = [
    'postfix' => ['mail', 'text:Pf'], 'dovecot' => ['mail', 'text:Dc'], 'opendkim' => ['mail', 'text:DK'], 'rspamd' => ['mail', 'text:Rs'],
    'bind' => ['cert', 'text:BI'], 'nsd' => ['cert', 'text:NS'], 'knot-dns' => ['cert', 'text:Kn'], 'powerdns' => ['cert', 'text:PD'],
    'zerossl' => ['cert', 'text:ZS'], 'buypass' => ['cert', 'text:BP'], 'wildcard-ssl' => ['cert', 'wildcard'], 'custom-ssl' => ['cert', 'cert'],
    'cloudflare' => ['cert', 'cloud'], 'http3' => ['web', 'bolt'], 'ftp' => ['tool', 'folder'], 'clamav' => ['security', 'bug'],
    'backups' => ['tool', 'backup'], 'kernel-patching' => ['security', 'chip'], 'ffmpeg' => ['tool', 'play'], 'selinux' => ['security', 'shieldlock'],
    'systemd' => ['tool', 'gear'],
    'kernelcare' => ['security', 'text:KC'], 'canonical-livepatch' => ['security', 'text:LP'], 'kpatch' => ['security', 'text:kp'],
    'pure-ftpd' => ['tool', 'text:PF'], 'openssh-sftp' => ['tool', 'text:SF'], 's3-storage' => ['tool', 'text:S3'], 'google-drive' => ['tool', 'text:GD'],
    'ssh' => ['security', 'key'], 'security-audit' => ['security', 'shieldcheck'], 'modsecurity' => null, 'file-integrity' => ['security', 'docshield'],
    'tls-audit' => ['security', 'lockcheck'], 'advisories' => ['security', 'alert'], 'shell-access' => ['security', 'terminal'],
    'security-policies' => ['security', 'clipboard'], 'two-factor' => ['security', 'phone'], 'anti-intrusion' => null, 'compiler-access' => ['security', 'brackets'],
    'smtp-restrictions' => ['security', 'mailx'], 'outgoing-connections' => ['security', 'arrowout'], 'brute-force-protection' => ['security', 'shieldx'],
    'access-lists' => ['security', 'list'], 'password-strength' => ['security', 'dots'], 'fork-bomb-protection' => ['security', 'tree'],
    'traceroute-control' => ['security', 'route'],
];
// Tiles that are NimVor's own add-ons reuse the add-on's tile.
foreach (['modsecurity', 'anti-intrusion'] as $s) {
    $src = dirname(__DIR__) . '/website/public/assets/img/addons/' . $s . '.png';
    if (is_file($src) && ($force || !is_file($dir . $s . '.png'))) {
        copy($src, $dir . $s . '.png');
    }
}
$src = dirname(__DIR__) . '/website/public/assets/img/addons/roundcube.png';
if (is_file($src) && ($force || !is_file($dir . 'roundcube.png'))) {
    copy($src, $dir . 'roundcube.png');
}

/** @return \GdImage */
function canvas(array $colors)
{
    $im = imagecreatetruecolor(T, T);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    [$a, $b] = $colors;
    $r = 44 * S;
    // gradient on a square, then the corners are cut
    for ($y = 0; $y < T; $y++) {
        for ($x = 0; $x < T; $x++) {
            $inside = true;
            foreach ([[$r, $r], [T - $r, $r], [$r, T - $r], [T - $r, T - $r]] as [$cx, $cy]) {
                if (($x < $r || $x >= T - $r) && ($y < $r || $y >= T - $r) && (($x < $r) === ($cx === $r)) && (($y < $r) === ($cy === $r))) {
                    $inside = ($x - $cx) ** 2 + ($y - $cy) ** 2 <= $r * $r;
                }
            }
            if (!$inside) {
                continue;
            }
            $t = ($x + $y) / (2 * T);
            $c = [(int) ((($a >> 16) & 255) * (1 - $t) + (($b >> 16) & 255) * $t), (int) ((($a >> 8) & 255) * (1 - $t) + (($b >> 8) & 255) * $t), (int) (($a & 255) * (1 - $t) + ($b & 255) * $t)];
            imagesetpixel($im, $x, $y, imagecolorallocatealpha($im, $c[0], $c[1], $c[2], 0));
        }
    }
    imagealphablending($im, true);
    return $im;
}

/** Glyph coordinates are on a 0..100 grid, centred on the tile. */
function px(float $v): int { return (int) round((46 + $v * 0.5 + 0) * S * 192 / 192 * 1.0 + 0); }
final class G
{
    public function __construct(public $im, public int $white, public int $w = 9) {}
    public function p(float $v): int { return (int) round((($v / 100) * 112 + 40) * S); }
    public function line(float $x1, float $y1, float $x2, float $y2): void
    {
        imagesetthickness($this->im, $this->w * S);
        imageline($this->im, $this->p($x1), $this->p($y1), $this->p($x2), $this->p($y2), $this->white);
        imagesetthickness($this->im, 1);
        $r = (int) ($this->w * S / 2);
        imagefilledellipse($this->im, $this->p($x1), $this->p($y1), 2 * $r, 2 * $r, $this->white);
        imagefilledellipse($this->im, $this->p($x2), $this->p($y2), 2 * $r, 2 * $r, $this->white);
    }
    /** @param list<array{0: float, 1: float}> $pts */
    public function poly(array $pts, bool $close = false): void
    {
        for ($i = 0; $i < count($pts) - 1; $i++) {
            $this->line($pts[$i][0], $pts[$i][1], $pts[$i + 1][0], $pts[$i + 1][1]);
        }
        if ($close) {
            $this->line($pts[count($pts) - 1][0], $pts[count($pts) - 1][1], $pts[0][0], $pts[0][1]);
        }
    }
    public function arc(float $cx, float $cy, float $r, float $a0, float $a1): void
    {
        $pts = [];
        for ($i = 0; $i <= 24; $i++) {
            $a = deg2rad($a0 + ($a1 - $a0) * $i / 24);
            $pts[] = [$cx + $r * cos($a), $cy + $r * sin($a)];
        }
        $this->poly($pts);
    }
    public function circle(float $cx, float $cy, float $r): void { $this->arc($cx, $cy, $r, 0, 360); }
    public function dot(float $x, float $y, float $r = 5): void { imagefilledellipse($this->im, $this->p($x), $this->p($y), (int) (2 * $r * S * 1.12), (int) (2 * $r * S * 1.12), $this->white); }
    public function rect(float $x1, float $y1, float $x2, float $y2): void { $this->poly([[$x1, $y1], [$x2, $y1], [$x2, $y2], [$x1, $y2]], true); }
    public function shield(float $dy = 0): void { $this->poly([[50, 10 + $dy], [20, 22 + $dy], [20, 50 + $dy], [32, 72 + $dy], [50, 88 + $dy], [68, 72 + $dy], [80, 50 + $dy], [80, 22 + $dy]], true); }
}

function glyph(G $g, string $name): void
{
    switch ($name) {
        case 'shieldcheck': $g->shield(); $g->poly([[36, 50], [46, 60], [64, 40]]); break;
        case 'shieldx': $g->shield(); $g->line(38, 38, 62, 62); $g->line(62, 38, 38, 62); break;
        case 'shieldlock': $g->shield(); $g->rect(38, 48, 62, 66); $g->arc(50, 48, 8, 180, 360); break;
        case 'docshield': $g->poly([[26, 12], [60, 12], [76, 28], [76, 88], [26, 88]], true); $g->line(60, 12, 60, 28); $g->line(60, 28, 76, 28); $g->poly([[38, 56], [48, 66], [66, 46]]); break;
        case 'lockcheck': $g->rect(24, 44, 76, 86); $g->arc(50, 44, 16, 180, 360); $g->poly([[38, 66], [47, 75], [63, 57]]); break;
        case 'alert': $g->poly([[50, 14], [88, 82], [12, 82]], true); $g->line(50, 40, 50, 60); $g->dot(50, 71, 3.5); break;
        case 'terminal': $g->rect(12, 20, 88, 80); $g->poly([[26, 38], [40, 50], [26, 62]]); $g->line(48, 64, 68, 64); break;
        case 'clipboard': $g->rect(24, 20, 76, 88); $g->rect(38, 10, 62, 26); $g->line(36, 48, 64, 48); $g->line(36, 62, 64, 62); $g->line(36, 76, 52, 76); break;
        case 'phone': $g->rect(30, 10, 70, 90); $g->line(44, 20, 56, 20); $g->poly([[40, 56], [48, 64], [62, 44]]); break;
        case 'brackets': $g->poly([[34, 22], [14, 50], [34, 78]]); $g->poly([[66, 22], [86, 50], [66, 78]]); $g->line(56, 20, 44, 80); break;
        case 'mailx': $g->rect(12, 24, 88, 76); $g->poly([[14, 28], [50, 54], [86, 28]]); $g->line(62, 62, 86, 88); $g->line(86, 62, 62, 88); break;
        case 'arrowout': $g->rect(14, 30, 62, 84); $g->line(40, 60, 86, 14); $g->poly([[58, 14], [86, 14], [86, 42]]); break;
        case 'list': $g->line(14, 26, 20, 26); $g->line(32, 26, 86, 26); $g->line(14, 50, 20, 50); $g->line(32, 50, 86, 50); $g->line(14, 74, 20, 74); $g->line(32, 74, 70, 74); break;
        case 'dots': $g->rect(12, 32, 88, 68); foreach ([28, 42, 56, 70] as $x) { $g->dot($x, 50, 4); } break;
        case 'tree': $g->circle(50, 22, 9); $g->circle(26, 70, 9); $g->circle(74, 70, 9); $g->line(46, 30, 30, 62); $g->line(54, 30, 70, 62); $g->line(36, 72, 64, 72); break;
        case 'route': $g->circle(20, 74, 8); $g->circle(80, 26, 8); $g->poly([[26, 68], [40, 50], [30, 38], [52, 36], [70, 32]]); $g->line(50, 70, 76, 70); $g->dot(50, 70, 3); break;
        case 'key': $g->circle(30, 50, 16); $g->line(46, 50, 88, 50); $g->line(76, 50, 76, 66); $g->line(62, 50, 62, 62); break;
        case 'bug': $g->arc(50, 52, 24, 0, 360); $g->line(50, 28, 50, 76); $g->line(26, 46, 74, 46); $g->line(26, 62, 74, 62); $g->line(34, 28, 24, 16); $g->line(66, 28, 76, 16); $g->line(26, 40, 12, 36); $g->line(74, 40, 88, 36); break;
        case 'chip': $g->rect(28, 28, 72, 72); $g->rect(42, 42, 58, 58); foreach ([38, 50, 62] as $v) { $g->line($v, 12, $v, 28); $g->line($v, 72, $v, 88); $g->line(12, $v, 28, $v); $g->line(72, $v, 88, $v); } break;
        case 'play': $g->rect(12, 22, 88, 78); $g->poly([[42, 38], [64, 50], [42, 62]], true); break;
        case 'gear': $g->circle(50, 50, 14); $g->circle(50, 50, 30); foreach ([0, 45, 90, 135] as $a) { $r = deg2rad($a); $g->line(50 + 30 * cos($r), 50 + 30 * sin($r), 50 + 42 * cos($r), 50 + 42 * sin($r)); $g->line(50 - 30 * cos($r), 50 - 30 * sin($r), 50 - 42 * cos($r), 50 - 42 * sin($r)); } break;
        case 'folder': $g->poly([[12, 28], [38, 28], [46, 38], [88, 38], [88, 80], [12, 80]], true); break;
        case 'backup': $g->arc(50, 50, 34, 40, 330); $g->poly([[84, 20], [84, 40], [64, 40]]); $g->line(50, 34, 50, 52); $g->line(50, 52, 64, 60); break;
        case 'cloud': $g->arc(34, 58, 16, 90, 270); $g->arc(52, 42, 20, 180, 360); $g->arc(72, 56, 16, 270, 450); $g->line(34, 74, 72, 72); break;
        case 'bolt': $g->poly([[58, 10], [24, 56], [48, 56], [42, 90], [78, 40], [54, 40]], true); break;
        case 'wildcard': $g->rect(26, 46, 74, 88); $g->arc(50, 46, 14, 180, 360); foreach ([[50, 62], [40, 76], [60, 76]] as [$x, $y]) { $g->dot($x, $y, 2.5); } break;
        case 'cert': $g->poly([[16, 14], [84, 14], [84, 66], [16, 66]], true); $g->line(28, 32, 72, 32); $g->line(28, 46, 56, 46); $g->circle(66, 74, 10); $g->poly([[60, 82], [58, 96], [66, 90], [74, 96], [72, 82]]); break;
    }
}

foreach ($tiles as $slug => $def) {
    $file = $dir . $slug . '.png';
    if ($def === null || (is_file($file) && !$force)) {
        continue;
    }
    $im = canvas($pal[$def[0]]);
    $white = imagecolorallocate($im, 255, 255, 255);
    if (str_starts_with($def[1], 'text:')) {
        $text = substr($def[1], 5);
        $size = 70 * S;
        $box = imagettfbbox($size, 0, $font, $text);
        $w = $box[2] - $box[0];
        $h = $box[1] - $box[7];
        imagettftext($im, $size, 0, (int) ((T - $w) / 2 - $box[0]), (int) ((T + $h) / 2 - $box[1] + $h * 0.0 + ($box[1] - $box[7] > 0 ? 0 : 0)), $white, $font, $text);
    } else {
        glyph(new G($im, $white), $def[1]);
    }
    $out = imagecreatetruecolor(192, 192);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
    imagecopyresampled($out, $im, 0, 0, 0, 0, 192, 192, T, T);
    imagepng($out, $file, 9);
    echo "drew {$slug}\n";
}
