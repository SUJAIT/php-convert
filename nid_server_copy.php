<?php


 

//   Load .env 
function loadEnv(string $path): void
{
    if (!file_exists($path)) return;
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (!str_contains($line, '=')) continue;
        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value, " \t\n\r\0\x0B\"'");
        if (!array_key_exists($key, $_ENV)) {
            $_ENV[$key] = $value;
            putenv("$key=$value");
        }
    }
}

loadEnv(__DIR__ . '/.env');

//  Config 
define('NID_API_KEY',    getenv('PHP_NID_API_KEY')   ?: 'fallback_key');
define('NID_API_BASE',   getenv('PHP_NID_API_BASE')  ?: 'https://your-api.com');
define('SERVICE_CHARGE', (int)(getenv('SERVICE_CHARGE') ?: 50));

//   Routing  

header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? 'search';

match ($action) {
    'charge' => handleCharge(),
    'search' => handleSearch(),
    'pdf'    => handlePdf(),
    default  => jsonError(400, 'Invalid action'),
};

//   Handlers 

function handleCharge(): void
{
    jsonSuccess(['charge' => SERVICE_CHARGE]);
}

function handleSearch(): void
{
    [$nid, $dob] = validateParams();
    $data = fetchNidData($nid, $dob);
    jsonSuccess(['data' => $data]);
}

function handlePdf(): void
{
    [$nid, $dob] = validateParams();
    $data = fetchNidData($nid, $dob);

    $pdfBytes = generatePdf($data);

     
    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="NID_PHP_' . $nid . '.pdf"');
    header('Content-Length: ' . strlen($pdfBytes));
    echo $pdfBytes;
    exit;
}

//   Validation 

function validateParams(): array
{
    $nid = trim($_GET['nid'] ?? '');
    $dob = trim($_GET['dob'] ?? '');

    if (!$nid || !$dob) {
        jsonError(400, 'NID এবং জন্ম তারিখ দিন');
    }

    if (strlen($nid) !== 10 && strlen($nid) !== 17) {
        jsonError(400, 'NID অবশ্যই ১০ বা ১৭ সংখ্যার হতে হবে। ১৩ অঙ্কের NID হলে জন্মসাল যোগ করে ১৭ অঙ্কের করুন।');
    }

    return [$nid, $dob];
}

 

function fetchNidData(string $nid, string $dob): array
{
    $url = NID_API_BASE . '?key=' . urlencode(NID_API_KEY)
         . '&nid=' . urlencode($nid)
         . '&dob=' . urlencode($dob);

    $ctx = stream_context_create([
        'http' => [
            'method'          => 'GET',
            'timeout'         => 15,
            'ignore_errors'   => true,
            'header'          => "Accept: application/json\r\n",
        ],
    ]);

    $body = @file_get_contents($url, false, $ctx);

    if ($body === false) {
        jsonError(502, 'সরকারি সার্ভার ডাউন হয়েছে, অনুগ্রহ করে কিছুক্ষণ পরে আবার চেষ্টা করুন।', 'NID_API_ERROR');
    }

    $raw = json_decode($body, true);
    if (!is_array($raw)) {
        jsonError(502, 'সরকারি সার্ভার ডাউন হয়েছে, অনুগ্রহ করে কিছুক্ষণ পরে আবার চেষ্টা করুন।', 'NID_API_ERROR');
    }

    return normaliseResponse($raw);
}

function normaliseResponse(array $raw): array
{
   
    $isSuccess = ($raw['Success'] ?? '') === 'True'
              || ($raw['success'] ?? '') === 'success'
              || ($raw['status']  ?? '') === 'success';

    if (!$isSuccess) {
        $msg = $raw['Type'] ?? $raw['type'] ?? '';
        if ($msg === 'Data Error') {
            jsonError(404, 'তথ্য পাওয়া যায়নি। NID নম্বর বা তারিখ সঠিক নয়।', 'NID_NOT_FOUND');
        }
        jsonError(502, 'সরকারি সার্ভার ডাউন হয়েছে, অনুগ্রহ করে কিছুক্ষণ পরে আবার চেষ্টা করুন।', 'NID_API_ERROR');
    }

    $s = fn($k) => (string)($raw[$k] ?? '');
    $n = fn($k) => (int)($raw[$k] ?? 0);

    return [
        'name'          => $s('name'),
        'nameEn'        => $s('nameEn'),
        'nid'           => $s('nid'),
        'pin'           => $s('pin'),
        'dob'           => $s('dob'),
        'father'        => $s('father'),
        'fatherNid'     => $s('fatherNid'),
        'mother'        => $s('mother'),
        'motherNid'     => $s('motherNid'),
        'spouse'        => $s('spouse'),
        'bloodGroup'    => $s('bloodGroup'),
        'gender'        => $s('gender'),
        'birthPlace'    => $s('birthPlace'),
        'religion'      => $s('religion'),
        'occupation'    => $s('occupation'),
        'mobile'        => $s('mobile'),
        'voterNo'       => $s('voterNo'),
        'voterArea'     => $s('voterArea'),
        'voterAreaCode' => $n('voterAreaCode'),
        'slNo'          => $n('slNo'),
        'preAddressLine'=> $s('preAddressLine'),
        'perAddressLine'=> $s('perAddressLine'),
        'photo'         => $s('photo'),
    ];
}

//   PDF generation  

function generatePdf(array $data): string
{
    $html = buildHtml($data);

    
    $pdf = tryWkhtmltopdf($html);
    if ($pdf !== null) return $pdf;

 
    $pdf = tryMpdf($html);
    if ($pdf !== null) return $pdf;

 
    $pdf = tryChromium($html);
    if ($pdf !== null) return $pdf;

    jsonError(500, 'PDF তৈরিতে সমস্যা। wkhtmltopdf, mPDF, বা Chromium ইনস্টল করুন।');
}

function tryWkhtmltopdf(string $html): ?string
{
   
    $bin = trim(shell_exec('which wkhtmltopdf 2>/dev/null') ?? '');
    
   
    $bin = 'C:\\Program Files\\wkhtmltopdf\\bin\\wkhtmltopdf.exe';
    
    if (!file_exists($bin)) return null;   

    $tmp  = sys_get_temp_dir() . '/nid_' . uniqid() . '.html';
    $out  = sys_get_temp_dir() . '/nid_' . uniqid() . '.pdf';
    file_put_contents($tmp, $html);

$cmd = '"' . $bin . '"'
     . ' --page-width 750px --page-height 1000px'
     . ' --margin-top 0 --margin-right 0 --margin-bottom 0 --margin-left 0'
     . ' --print-media-type --enable-local-file-access --quiet'
     . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg($out);

shell_exec($cmd);  

    $pdf = is_file($out) ? file_get_contents($out) : null;
    @unlink($tmp);
    @unlink($out);
    return $pdf ?: null;
}

function tryMpdf(string $html): ?string
{
 
    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!file_exists($autoload)) return null;
    require_once $autoload;
    if (!class_exists('\Mpdf\Mpdf')) return null;

    try {
        $mpdf = new \Mpdf\Mpdf([
            'format'        => [750, 1000],    
            'margin_top'    => 0,
            'margin_right'  => 0,
            'margin_bottom' => 0,
            'margin_left'   => 0,
        ]);
        $mpdf->WriteHTML($html);
        return $mpdf->Output('', 'S');
    } catch (\Exception $e) {
        return null;
    }
}

function tryChromium(string $html): ?string
{
    foreach ([
        'chromium-browser', 'chromium', 'google-chrome', 'google-chrome-stable',
    ] as $bin) {
        $path = trim(shell_exec("which $bin 2>/dev/null") ?? '');
        if (!$path) continue;

        $tmp = sys_get_temp_dir() . '/nid_' . uniqid() . '.html';
        $out = sys_get_temp_dir() . '/nid_' . uniqid() . '.pdf';
        file_put_contents($tmp, $html);

        $cmd = escapeshellcmd($path)
             . ' --headless --disable-gpu --no-sandbox --disable-dev-shm-usage'
             . ' --print-to-pdf=' . escapeshellarg($out)
             . ' --print-to-pdf-no-header'
             . ' ' . escapeshellarg('file://' . $tmp);
        shell_exec($cmd . ' 2>/dev/null');

        $pdf = is_file($out) ? file_get_contents($out) : null;
        @unlink($tmp);
        @unlink($out);
        if ($pdf) return $pdf;
    }
    return null;
}

//   HTML builder  

function buildHtml(array $d): string
{
    $safe = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
    $or   = fn($v, $fb = 'N/A') => (isset($v) && trim((string)$v) !== '') ? $v : $fb;

    //   fonts (base64 embed, same as TS) 
    $fontDir    = __DIR__;
    $fontNormal = base64EncodeFile($fontDir . '/SolaimanLipi-Normal.ttf');
    $fontBold   = base64EncodeFile($fontDir . '/SolaimanLipi-Bold.ttf');

    //   background image  
    $bgBase64 = base64EncodeFile(__DIR__ . '/cbimage.png', 'image/png');

    // photo
    $photoSrc = '';
    if (!empty($d['photo'])) {
        $photoSrc = remoteToBase64($d['photo'], 'image/jpeg');
    }
    $photoTag = $photoSrc
        ? '<img src="' . $photoSrc . '" height="140px" width="121px" style="border-radius:10px"/>'
        : '<div style="width:121px;height:140px;background:#eee;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:11px;color:#999;">No Photo</div>';

    // ── QR code  
    $qrText = urlencode($d['nameEn'] . ' ' . $d['nid'] . ' ' . $d['dob']);
    $qrUrl  = "https://api.qrserver.com/v1/create-qr-code/?ecc=L&size=100x100&data={$qrText}";
    $qrSrc  = remoteToBase64($qrUrl, 'image/png');
    $qrTag  = $qrSrc
        ? '<img src="' . $qrSrc . '" height="100px" width="100px"/>'
        : '<div style="width:100px;height:100px;border:1px solid #999;">QR</div>';

    $bloodColor = 'rgb(247, 0, 0)';

    // All values escaped for HTML output
    $name           = $safe($d['name']);
    $nameEn         = $safe($d['nameEn']);
    $nid            = $safe($d['nid']);
    $pin            = $safe($d['pin'] ?? '');
    $dob            = $safe($d['dob']);
    $voterNo        = $safe($d['voterNo'] ?? '');
    $slNo           = $safe($d['slNo'] ?? '');
    $voterAreaCode  = $safe($d['voterAreaCode'] ?? '');
    $father         = $safe($or($d['father'] ?? ''));
    $mother         = $safe($or($d['mother'] ?? ''));
    $spouse         = $safe($or($d['spouse'] ?? ''));
    $gender         = $safe($d['gender'] ?? '');
    $religion       = $safe($or($d['religion'] ?? ''));
    $birthPlace     = $safe($d['birthPlace'] ?? '');
    $bloodGroup     = $safe($or($d['bloodGroup'] ?? ''));
    $preAddress     = $safe($d['preAddressLine'] ?? '');
    $perAddress     = $safe($d['perAddressLine'] ?? '');

    $fontFaceNormal = $fontNormal
        ? "@font-face { font-family:'SolaimanLipi'; src:url(data:font/truetype;charset=utf-8;base64,{$fontNormal}) format('truetype'); font-weight:normal; font-style:normal; }"
        : '';
    $fontFaceBold = $fontBold
        ? "@font-face { font-family:'SolaimanLipi'; src:url(data:font/truetype;charset=utf-8;base64,{$fontBold}) format('truetype'); font-weight:bold; font-style:normal; }"
        : '';

    //   HTML   pixel-perfect replica of the TS template  
    return <<<HTML
<!DOCTYPE html>
<html lang="bn">
<head>
  <meta charset="UTF-8"/>
  <style>
    {$fontFaceNormal}
    {$fontFaceBold}
    * { margin:0; padding:0; box-sizing:border-box; }
    body {
      text-align:center; margin:0; padding:0;
      font-family:'SolaimanLipi', Arial, sans-serif !important;
      -webkit-font-smoothing:antialiased;
    }
    .background { position:relative; width:750px; height:1000px; margin:auto; text-align:left; }
    .crane      { position:absolute; top:0; left:0; z-index:0; }
    .abs        { position:absolute; font-family:'SolaimanLipi', sans-serif !important; color:rgb(7,7,7); z-index:1; }
    b, strong   { font-weight:bold; }
  </style>
</head>
<body>
  <div class="background">
    <img class="crane" src="{$bgBase64}" height="1000px" width="750px">
 
    <div class="abs" style="left:30%;top:6.2%;font-size:16px;color:rgb(255,224,0);"><b>National Identity Registration Wing (NIDW)</b></div>
    <div class="abs" style="left:37%;top:9.2%;font-size:14px;color:rgb(255,47,161);"><b>Select Your Search Category</b></div>
    <div class="abs" style="left:45%;top:11.2%;font-size:12px;color:rgb(8,121,4);">Search By NID / Voter No.</div>
    <div class="abs" style="left:45%;top:12.5%;font-size:12px;color:rgb(7,119,184);">Search By Form No.</div>
    <div class="abs" style="left:30%;top:15.2%;font-size:12px;color:rgb(252,0,0);"><b>NID or Voter No*</b></div>
    <div class="abs" style="left:45%;top:15.2%;font-size:12px;color:rgb(143,143,143);">{$nid}</div>
    <div class="abs" style="left:62.9%;top:15.4%;font-size:11px;color:#fff;">Submit</div>
    <div class="abs" style="left:89%;top:9.9%;font-size:11px;color:#fff;">Home</div>

 
    <div class="abs" style="left:37.5%;top:25.4%;font-size:16px;"><b>জাতীয় পরিচিতি তথ্য</b></div>
    <div class="abs" style="left:37.3%;top:28.3%;font-size:13px;">জাতীয় পরিচয় পত্র নম্বর</div>
    <div class="abs" style="left:55%;top:28.3%;font-size:14px;">{$nid}</div>
    <div class="abs" style="left:37.3%;top:30.9%;font-size:13px;">পিন নম্বর</div>
    <div class="abs" style="left:55%;top:30.9%;font-size:14px;">{$pin}</div>
    <div class="abs" style="left:37.3%;top:33.5%;font-size:13px;">ভোটার নম্বর</div>
    <div class="abs" style="left:55%;top:33.5%;font-size:14px;">{$voterNo}</div>
    <div class="abs" style="left:37.3%;top:36.2%;font-size:14px;">সিরিয়াল নম্বর</div>
    <div class="abs" style="left:55%;top:36.2%;font-size:14px;">{$slNo}</div>
    <div class="abs" style="left:37.3%;top:38.8%;font-size:14px;">ভোটার এলাকা নম্বর</div>
    <div class="abs" style="left:55%;top:38.8%;font-size:14px;">{$voterAreaCode}</div>

   
    <div class="abs" style="left:37.5%;top:41.5%;font-size:16px;"><b>ব্যক্তিগত তথ্য</b></div>
    <div class="abs" style="left:37.3%;top:44.2%;font-size:14px;">নাম (বাংলা)</div>
    <div class="abs" style="left:55%;top:44.2%;font-size:14px;font-weight:bold;">{$name}</div>
    <div class="abs" style="left:37.3%;top:46.9%;font-size:14px;">নাম (ইংরেজি)</div>
    <div class="abs" style="left:55%;top:46.9%;font-size:14px;">{$nameEn}</div>
    <div class="abs" style="left:37.3%;top:49.5%;font-size:14px;">জন্ম তারিখ</div>
    <div class="abs" style="left:55%;top:49.5%;font-size:14px;">{$dob}</div>
    <div class="abs" style="left:37.3%;top:52.2%;font-size:14px;">পিতার নাম</div>
    <div class="abs" style="left:55%;top:52.2%;font-size:14px;">{$father}</div>
    <div class="abs" style="left:37.3%;top:54.7%;font-size:14px;">মাতার নাম</div>
    <div class="abs" style="left:55%;top:54.7%;font-size:14px;">{$mother}</div>
    <div class="abs" style="left:37.3%;top:57.5%;font-size:14px;">স্বামী / স্ত্রীর নাম</div>
    <div class="abs" style="left:55%;top:57.5%;font-size:14px;">{$spouse}</div>

   
    <div class="abs" style="left:37.5%;top:60%;font-size:16px;"><b>অন্যান্য তথ্য</b></div>
    <div class="abs" style="left:37.3%;top:63.4%;font-size:14px;">লিঙ্গ</div>
    <div class="abs" style="left:55%;top:63.4%;font-size:14px;">{$gender}</div>
    <div class="abs" style="left:37.3%;top:66%;font-size:14px;">ধর্ম</div>
    <div class="abs" style="left:55%;top:66%;font-size:14px;">{$religion}</div>
    <div class="abs" style="left:37.3%;top:68.6%;font-size:14px;">জন্মস্থান</div>
    <div class="abs" style="left:55%;top:68.6%;font-size:14px;">{$birthPlace}</div>
    <div class="abs" style="left:37.3%;top:71.3%;font-size:14px;">রক্তের গ্রুপ</div>
    <div class="abs" style="left:55%;top:71.3%;font-size:14px;color:{$bloodColor};font-weight:bold;">{$bloodGroup}</div>

     
    <div class="abs" style="left:37.5%;top:74%;font-size:16px;"><b>বর্তমান ঠিকানা</b></div>
    <div class="abs" style="left:37.3%;top:76.8%;width:48%;font-size:11px;line-height:1.5;">{$preAddress}</div>

    <div class="abs" style="left:37.5%;top:82.9%;font-size:16px;"><b>স্থায়ী ঠিকানা</b></div>
    <div class="abs" style="left:37.3%;top:85.7%;width:48%;font-size:11px;line-height:1.5;">{$perAddress}</div>

   
    <div style="position:absolute;top:93%;width:100%;font-size:11px;text-align:center;color:red;">উপরে প্রদর্শিত তথ্যসমূহ জাতীয় পরিচয়পত্র সংশ্লিষ্ট, ভোটার তালিকার সাথে সরাসরি সম্পর্কযুক্ত নয়।</div>
    <div style="position:absolute;top:94.5%;width:100%;text-align:center;font-size:11px;color:rgb(3,3,3);">This is Software Generated Report From Bangladesh Election Commission, Signature &amp; Seal Aren't Required.</div>

 
    <div class="abs" style="left:16%;top:24%;">{$photoTag}</div>
    <div class="abs" style="left:15.5%;top:38.7%;width:130px;height:32px;display:flex;align-items:center;justify-content:center;font-weight:bold;font-size:13px;text-align:center;">
      <div style="flex:1;">{$nameEn}</div>
    </div>

    <!-- QR code -->
    <div class="abs" style="left:17.5%;top:42.5%;">{$qrTag}</div>
  </div>
</body>
</html>
HTML;
}

//   Helpers 

 
function base64EncodeFile(string $path, string $mime = 'font/truetype'): string
{
    if (!is_file($path)) return '';
    $data = @file_get_contents($path);
    if (!$data) return '';
    if ($mime === 'font/truetype') {
      
        return base64_encode($data);
    }
    return 'data:' . $mime . ';base64,' . base64_encode($data);
}

 
function remoteToBase64(string $url, string $mime): string
{
    $ctx = stream_context_create([
        'http' => ['method' => 'GET', 'timeout' => 10, 'ignore_errors' => true],
    ]);
    $data = @file_get_contents($url, false, $ctx);
    if (!$data) return '';
    return 'data:' . $mime . ';base64,' . base64_encode($data);
}

 
function jsonSuccess(array $payload): void
{
    echo json_encode(array_merge(['success' => true], $payload), JSON_UNESCAPED_UNICODE);
    exit;
}

 
function jsonError(int $status, string $message, string $code = ''): never
{
    http_response_code($status);
    $body = ['success' => false, 'message' => $message];
    if ($code) $body['code'] = $code;
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}
