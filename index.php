<?php
/**
 * Minimal QR Generator & Tracker (single-file, shared-host friendly)
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

session_set_cookie_params([
  'path' => '/', 'httponly' => true, 'samesite' => 'Lax'
]);
session_start();

if (isset($_GET['debug_session'])) {
  header('Content-Type: text/plain');
  var_export($_SESSION);
  exit;
}

/* ====== CONFIG ====== */
const DB_FILE   = __DIR__ . '/qr.db';
const DATA_FILE = __DIR__ . '/qr_links.json';
const HITS_FILE = __DIR__ . '/qr_hits.json';
const BASE_URL  = ''; // auto-detect if empty
/* ====== AUTH ====== */
const ADMIN_SESSION_KEY = 'is_admin';
// password_hash('seninsifre', PASSWORD_DEFAULT) çıktısını buraya koyarsan local admin açılır
const LOCAL_ADMIN_PASS_HASH = ''; // boş => kapalı

function is_admin(){
  if (!empty($_SESSION[ADMIN_SESSION_KEY])) return true;
  if (!empty($_SESSION['qr_is_admin'])) return true;
  return false;
}

function base_url(){
  if (BASE_URL) return rtrim(BASE_URL,'/').'/';
  $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
  $host  = $_SERVER['HTTP_HOST'] ?? 'localhost';
  $path  = rtrim(dirname($_SERVER['SCRIPT_NAME']),'/');
  return rtrim($proto.'://'.$host.$path,'/').'/';
}
function post($k,$d=''){ return $_POST[$k] ?? $d; }
function h($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
function now(){ return (new DateTime('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d H:i:s'); }
function make_slug($len=6){ $c='abcdefghjkmnpqrstuvwxyz23456789'; $o=''; for($i=0;$i<$len;$i++) $o.=$c[random_int(0,strlen($c)-1)]; return $o; }

/* ====== STORAGE LAYER ====== */
class Store {
  public $useSqlite=false; public $pdo=null;

  function __construct(){
    try{
      if (in_array('sqlite', \PDO::getAvailableDrivers(), true)){
        $this->pdo = new PDO('sqlite:'.DB_FILE);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // links
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS links(
           id INTEGER PRIMARY KEY AUTOINCREMENT,
           slug TEXT UNIQUE,
           url TEXT,
           title TEXT DEFAULT '',
           utm_source TEXT DEFAULT '',
           utm_medium TEXT DEFAULT '',
           utm_campaign TEXT DEFAULT '',
           utm_content TEXT DEFAULT '',
           created_at TEXT,
           img TEXT DEFAULT '',
           style_json TEXT DEFAULT ''
        );");
        // hits (baz kolonlar)
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS hits(
           id INTEGER PRIMARY KEY AUTOINCREMENT,
           link_id INTEGER, ts TEXT, ip TEXT, ua TEXT, ref TEXT
        );");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_hits_link ON hits(link_id)");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_hits_ts   ON hits(ts)");
        $this->useSqlite = true;
        $this->ensureCols();      // hits ek kolonlar
        $this->ensureLinkCols();  // links ek kolonlar
      }
    } catch (Throwable $e) { $this->useSqlite = false; }
  }

  // hits tablosuna eksik kolonları ekle
  private function ensureCols(){
    if (!$this->useSqlite) return;
    $cols = [];
    foreach($this->pdo->query("PRAGMA table_info(hits)") as $r){ $cols[$r['name']] = true; }
    foreach(['uid','lang','sw','sh','dpr','platform','os','browser','country','city'] as $c){
      if (empty($cols[$c])) $this->pdo->exec("ALTER TABLE hits ADD COLUMN $c TEXT");
    }
  }

  // links tablosuna eksik kolonları ekle
  private function ensureLinkCols(){
    if (!$this->useSqlite) return;
    $cols = [];
    foreach ($this->pdo->query("PRAGMA table_info(links)") as $r) {
      $cols[$r['name']] = true;
    }
    foreach (['title','utm_source','utm_medium','utm_campaign','utm_content','created_at','style_json','img'] as $c) {
      if (empty($cols[$c])) {
        $this->pdo->exec("ALTER TABLE links ADD COLUMN $c TEXT DEFAULT ''");
      }
    }
  }

  function create($url,$title='',$utm=[]){
    $utm = array_merge(['utm_source'=>'','utm_medium'=>'','utm_campaign'=>'','utm_content'=>''], $utm);

    if ($this->useSqlite){
      $st=$this->pdo->prepare('INSERT INTO links(slug,url,title,utm_source,utm_medium,utm_campaign,utm_content,created_at) VALUES(?,?,?,?,?,?,?,?)');
      for($i=0;$i<5;$i++){
        $slug = make_slug();
        try{
          $st->execute([$slug,$url,$title,$utm['utm_source'],$utm['utm_medium'],$utm['utm_campaign'],$utm['utm_content'],now()]);
          return ['slug'=>$slug,'id'=>$this->pdo->lastInsertId()];
        } catch (Throwable $e){
          if (stripos($e->getMessage(), 'UNIQUE')===false) throw $e;
        }
      }
      return ['error'=>'could-not-generate-unique-slug'];
    }

    // JSON fallback
    $data = $this->readJson(DATA_FILE);
    $slug = make_slug();
    while(isset($data[$slug])) $slug = make_slug();
    $data[$slug] = [
      'url'=>$url,'title'=>$title,'created_at'=>now(),
      'utm_source'=>$utm['utm_source'],'utm_medium'=>$utm['utm_medium'],
      'utm_campaign'=>$utm['utm_campaign'],'utm_content'=>$utm['utm_content'],
      'img'=>'', 'style_json'=>''
    ];
    $this->writeJson(DATA_FILE,$data);
    return ['slug'=>$slug,'id'=>$slug];
  }

  function getBySlug($slug){
    if ($this->useSqlite){
      $st=$this->pdo->prepare('SELECT * FROM links WHERE slug=?');
      $st->execute([$slug]);
      return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $data = $this->readJson(DATA_FILE);
    if (!isset($data[$slug])) return null;
    $v = $data[$slug];
    return [
      'id'=>$slug,'slug'=>$slug,'url'=>$v['url'],
      'title'=>$v['title']??'','created_at'=>$v['created_at']??'',
      'utm_source'=>$v['utm_source']??'',
      'utm_medium'=>$v['utm_medium']??'',
      'utm_campaign'=>$v['utm_campaign']??'',
      'utm_content'=>$v['utm_content']??'',
      'img'=>$v['img']??'','style_json'=>$v['style_json']??''
    ];
  }

  function listAll(){
    if ($this->useSqlite){
      return $this->pdo->query(
        'SELECT id,slug,url,title,utm_source,utm_medium,utm_campaign,utm_content,created_at,img,style_json
         FROM links ORDER BY id DESC'
      )->fetchAll(PDO::FETCH_ASSOC);
    }
    $data=$this->readJson(DATA_FILE); $rows=[];
    foreach($data as $slug=>$v){
      $rows[]=[
        'id'=>$slug,'slug'=>$slug,'url'=>$v['url'],
        'title'=>$v['title']??'','created_at'=>$v['created_at']??'',
        'utm_source'=>$v['utm_source']??'',
        'utm_medium'=>$v['utm_medium']??'',
        'utm_campaign'=>$v['utm_campaign']??'',
        'utm_content'=>$v['utm_content']??'',
        'img'=>$v['img']??'',
        'style_json'=>$v['style_json']??''
      ];
    }
    usort($rows,function($a,$b){ return strcmp($b['created_at'],$a['created_at']); });
    return $rows;
  }

  function hit($link){
    $row = [
      'ts'=>now(),
      'ip'=>$_SERVER['REMOTE_ADDR'] ?? '',
      'ua'=>substr($_SERVER['HTTP_USER_AGENT'] ?? '',0,250),
      'ref'=>substr($_SERVER['HTTP_REFERER'] ?? '',0,250)
    ];
    if ($this->useSqlite){
      $st=$this->pdo->prepare('INSERT INTO hits(link_id,ts,ip,ua,ref) VALUES(?,?,?,?,?)');
      $st->execute([$link['id'],$row['ts'],$row['ip'],$row['ua'],$row['ref']]);
      return;
    }
    $hits=$this->readJson(HITS_FILE); $k=$link['slug'];
    if(!isset($hits[$k])) $hits[$k]=[];
    $hits[$k][]=$row; $this->writeJson(HITS_FILE,$hits);
  }

  function stats($slug){
    if ($this->useSqlite){
      $lk=$this->getBySlug($slug); if(!$lk) return ['total'=>0,'recent'=>[]];
      $total = (int)$this->pdo->query("SELECT COUNT(*) FROM hits WHERE link_id=".$this->pdo->quote($lk['id']))->fetchColumn();
      // not: unique için uid kolonu ensureCols ile eklenecek ve ara sayfa POST'u ile dolduruluyor
      $st=$this->pdo->prepare('SELECT ts,ip,ref,lang,sw,sh,platform,os,browser,country,city FROM hits WHERE link_id=? ORDER BY id DESC LIMIT 50');
      $st->execute([$lk['id']]);
      // unique sayısını ayrıca hesapla (varsa uid kolonu üzerinden)
      $uni = 0;
      try{
        $uni = (int)$this->pdo->query("SELECT COUNT(DISTINCT uid) FROM hits WHERE link_id=".$this->pdo->quote($lk['id']))->fetchColumn();
      }catch(Throwable $e){ $uni = 0; }
      return ['total'=>$total,'unique'=>$uni,'recent'=>$st->fetchAll(PDO::FETCH_ASSOC)];
    }
    $hits=$this->readJson(HITS_FILE); $arr=$hits[$slug]??[];
    $total = count($arr);
    $uids = []; foreach ($arr as $x) { $uids[] = $x['uid'] ?? ''; }
    $uni = count(array_unique($uids));
    return ['total'=>$total,'unique'=>$uni,'recent'=>array_slice(array_reverse($arr),0,50)];
  }

  public function readJson($f){ if(!file_exists($f)) return []; $j=file_get_contents($f); return $j? json_decode($j,true):[]; }
  public function writeJson($f,$arr){ file_put_contents($f, json_encode($arr, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)); }
}

/* ===== Helpers ===== */
function build_target_url($row){
  $url = $row['url'];
  $utm = [];
  foreach(['utm_source','utm_medium','utm_campaign','utm_content'] as $k){
    if(!empty($row[$k])) $utm[$k] = $row[$k];
  }
  if (!$utm) return $url;
  $glue = (parse_url($url, PHP_URL_QUERY) ? '&' : '?');
  return $url . $glue . http_build_query($utm);
}

$store = new Store();

/* ===== Local admin (opsiyonel) ===== */
if (post('action')==='admin_login'){
  header('Content-Type: application/json; charset=UTF-8');
  if (!LOCAL_ADMIN_PASS_HASH){ echo json_encode(['ok'=>false,'error'=>'local-login-disabled']); exit; }
  $pass = post('password');
  if ($pass && password_verify($pass, LOCAL_ADMIN_PASS_HASH)){
    $_SESSION['qr_is_admin'] = true;
    echo json_encode(['ok'=>true]);
  } else {
    echo json_encode(['ok'=>false,'error'=>'bad-credentials']);
  }
  exit;
}

/* ====== REDIRECT ENTRY /qr/?go=SLUG ====== */
if (isset($_GET['go'])){
  $slug = preg_replace('~[^a-z0-9]~i','', $_GET['go']);
  $link = $store->getBySlug($slug);
  if(!$link){ http_response_code(404); echo 'Not found'; exit; }
  $target = build_target_url($link);
  ?>
  <!doctype html><html><head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Redirecting…</title>
  <script src="https://cdn.jsdelivr.net/npm/ua-parser-js@1.0.37/src/ua-parser.min.js"></script>
  </head><body style="margin:0;background:#0b0c10;color:#e6e6e6;font-family:system-ui,Segoe UI,Roboto,Helvetica,Arial,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh">
    <div style="text-align:center">
      <div style="opacity:.7;margin-bottom:12px">Redirecting…</div>
      <div class="spinner" style="width:28px;height:28px;border-radius:50%;border:3px solid #293041;border-top-color:#4f79ff;margin:0 auto;animation:spin 1s linear infinite"></div>
      <style>@keyframes spin{to{transform:rotate(360deg)}} </style>
    </div>
    <script>
      (async ()=>{
        try{
          const uid = localStorage.getItem('qr_uid') || (crypto.randomUUID ? crypto.randomUUID() : (Date.now()+'-'+Math.random().toString(36).slice(2)));
          localStorage.setItem('qr_uid', uid);
          const ua = new UAParser();
          const data = new FormData();
          data.append('action','hit');
          data.append('slug','<?php echo h($slug); ?>');
          data.append('uid', uid);
          data.append('lang', navigator.language || '');
          data.append('sw', window.innerWidth||0);
          data.append('sh', window.innerHeight||0);
          data.append('dpr', String(window.devicePixelRatio||1));
          data.append('platform', (ua.getDevice().type||'') || (navigator.platform||''));
          const os = ua.getOS(); data.append('os', (os.name||'') + (os.version?(' '+os.version):''));
          const br = ua.getBrowser(); data.append('browser', (br.name||'') + (br.version?(' '+br.version):''));
          const ctrl = new AbortController(); setTimeout(()=>ctrl.abort(), 1800);
          await fetch('<?php echo h(base_url()); ?>', {method:'POST', body:data, signal:ctrl.signal});
        }catch(e){}
        location.replace(<?php echo json_encode($target); ?>);
      })();
    </script>
  </body></html>
  <?php
  exit;
}

/* ====== API ====== */

if (post('action')==='create'){
  header('Content-Type: application/json; charset=UTF-8');
  if (!is_admin()){ echo json_encode(['ok'=>false,'error'=>'forbidden']); exit; }

  try{
    $url = trim(post('url')); $title = trim(post('title'));
    $utm = [
      'utm_source'=>trim(post('utm_source')),
      'utm_medium'=>trim(post('utm_medium')),
      'utm_campaign'=>trim(post('utm_campaign')),
      'utm_content'=>trim(post('utm_content')),
    ];
    if (!$url || !filter_var($url, FILTER_VALIDATE_URL)){
      echo json_encode(['ok'=>false,'error'=>'Valid URL required']); exit;
    }
    $res = $store->create($url,$title,$utm);
    if (!empty($res['error'])){ echo json_encode(['ok'=>false,'error'=>$res['error']]); exit; }
    $qrUrl = base_url().'?go='.$res['slug'];
    echo json_encode(['ok'=>true,'slug'=>$res['slug'],'qr'=>$qrUrl,'title'=>$title]); exit;
  } catch (Throwable $e){
    error_log('[QR create] '.$e->getMessage());
    echo json_encode(['ok'=>false,'error'=>'srv: '.$e->getMessage()]); exit;
  }
}

if (post('action')==='list'){
  header('Content-Type: application/json; charset=UTF-8');
  echo json_encode(['ok'=>true,'rows'=>$store->listAll(),'base'=>base_url(),'isAdmin'=>is_admin()]); exit;
}

if (post('action')==='hit'){
  header('Content-Type: application/json; charset=UTF-8');
  $slug = preg_replace('~[^a-z0-9]~i','', post('slug'));
  $lk = $store->getBySlug($slug);
  if(!$lk){ echo json_encode(['ok'=>false]); exit; }

  // istemciden gelenler:
  $uid = substr(post('uid')??'',0,64);
  $lang = substr(post('lang')??'',0,16);
  $sw = (int)(post('sw')??0);
  $sh = (int)(post('sh')??0);
  $dpr = substr(post('dpr')??'',0,8);
  $platform = substr(post('platform')??'',0,32);
  $os = substr(post('os')??'',0,64);
  $browser = substr(post('browser')??'',0,64);
  $ref = substr($_SERVER['HTTP_REFERER'] ?? '',0,250);

  // GeoIP (ipapi.co) – hızlı cache
  $ip = $_SERVER['REMOTE_ADDR'] ?? '';
  $geo = ['country'=>'','city'=>''];
  if ($ip){
    $cacheKey = __DIR__.'/geo_'.md5($ip).'.json';
    if (file_exists($cacheKey) && time()-filemtime($cacheKey) < 86400){
      $geo = json_decode(file_get_contents($cacheKey), true) ?: $geo;
    } else {
      $ch=curl_init("https://ipapi.co/".urlencode($ip)."/json/");
      curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>1.5]);
      $resp=curl_exec($ch); curl_close($ch);
      if($resp){ $j=@json_decode($resp,true); if($j){ $geo=['country'=>$j['country_name']??'','city'=>$j['city']??'']; file_put_contents($cacheKey,json_encode($geo)); } }
    }
  }

  if ($store->useSqlite){
    $st = $store->pdo->prepare('INSERT INTO hits(link_id,ts,ip,ua,ref,uid,lang,sw,sh,dpr,platform,os,browser,country,city) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([
      $lk['id'], now(), $ip, substr($_SERVER['HTTP_USER_AGENT'] ?? '',0,250), $ref,
      $uid,$lang,$sw,$sh,$dpr,$platform,$os,$browser,$geo['country'],$geo['city']
    ]);
  } else {
    $hits = $store->readJson(HITS_FILE); $k=$slug; if(!isset($hits[$k])) $hits[$k]=[];
    $hits[$k][] = [
      'ts'=>now(),'ip'=>$ip,'ua'=>substr($_SERVER['HTTP_USER_AGENT'] ?? '',0,250),'ref'=>$ref,
      'uid'=>$uid,'lang'=>$lang,'sw'=>$sw,'sh'=>$sh,'dpr'=>$dpr,'platform'=>$platform,'os'=>$os,'browser'=>$browser,
      'country'=>$geo['country'],'city'=>$geo['city']
    ];
    $store->writeJson(HITS_FILE,$hits);
  }
  echo json_encode(['ok'=>true]); exit;
}

if (post('action')==='save_image') {
  header('Content-Type: application/json; charset=UTF-8');
  if (!is_admin()){ echo json_encode(['ok'=>false,'error'=>'forbidden']); exit; }

  $slug = preg_replace('~[^a-z0-9]~i','', post('slug'));
  $lk = $store->getBySlug($slug); if(!$lk){ echo json_encode(['ok'=>false,'error'=>'not-found']); exit; }

  $dataURL = post('data_url'); // data:image/png;base64,...
  if (!$dataURL || strpos($dataURL,'data:image')!==0) {
    echo json_encode(['ok'=>false,'error'=>'bad-dataurl']); exit;
  }
  $dir = __DIR__.'/Qr_imgs';
  if (!is_dir($dir)) mkdir($dir, 0775, true);

  if (preg_match('~^data:image/\w+;base64,~', $dataURL)) {
    $data = base64_decode(substr($dataURL, strpos($dataURL, ',')+1));
  } else {
    echo json_encode(['ok'=>false,'error'=>'bad-dataurl']); exit;
  }

  $pathRel = 'Qr_imgs/'.$slug.'.png';
  $pathAbs = __DIR__.'/'.$pathRel;
  file_put_contents($pathAbs, $data);

  $style_json = trim(post('style_json')??'');
  if ($store->useSqlite){
    $st=$store->pdo->prepare('UPDATE links SET img=?, style_json=? WHERE id=?');
    $st->execute([$pathRel, $style_json, $lk['id']]);
  } else {
    $data = $store->readJson(DATA_FILE);
    $row  = $data[$slug] ?? [];
    $row['img']=$pathRel; $row['style_json']=$style_json;
    $data[$slug]=$row; $store->writeJson(DATA_FILE,$data);
  }

  echo json_encode(['ok'=>true,'img'=>$pathRel]); exit;
}

if (post('action')==='delete'){
  header('Content-Type: application/json; charset=UTF-8');
  if (!is_admin()){ echo json_encode(['ok'=>false,'error'=>'forbidden']); exit; }
  $slug = preg_replace('~[^a-z0-9]~i','', post('slug'));
  $lk = $store->getBySlug($slug); if(!$lk){ echo json_encode(['ok'=>false,'error'=>'not-found']); exit; }
  if ($store->useSqlite){
    $st=$store->pdo->prepare('DELETE FROM hits WHERE link_id=?'); $st->execute([$lk['id']]);
    $st=$store->pdo->prepare('DELETE FROM links WHERE id=?'); $st->execute([$lk['id']]);
  } else {
    $data=$store->readJson(DATA_FILE); unset($data[$slug]); $store->writeJson(DATA_FILE,$data);
    $hits=$store->readJson(HITS_FILE); unset($hits[$slug]); $store->writeJson(HITS_FILE,$hits);
  }
  echo json_encode(['ok'=>true]); exit;
}

if (post('action')==='update'){
  header('Content-Type: application/json; charset=UTF-8');
  if (!is_admin()){ echo json_encode(['ok'=>false,'error'=>'forbidden']); exit; }
  $slug = preg_replace('~[^a-z0-9]~i','', post('slug'));
  $lk = $store->getBySlug($slug); if(!$lk){ echo json_encode(['ok'=>false,'error'=>'not-found']); exit; }

  $url   = trim(post('url'));
  $title = trim(post('title'));
  $utm = [
    'utm_source'=>trim(post('utm_source')),
    'utm_medium'=>trim(post('utm_medium')),
    'utm_campaign'=>trim(post('utm_campaign')),
    'utm_content'=>trim(post('utm_content')),
  ];
  if ($url && !filter_var($url, FILTER_VALIDATE_URL)){ echo json_encode(['ok'=>false,'error'=>'invalid-url']); exit; }

  if ($store->useSqlite){
    $st=$store->pdo->prepare('UPDATE links SET url=?, title=?, utm_source=?, utm_medium=?, utm_campaign=?, utm_content=? WHERE id=?');
    $st->execute([$url?:$lk['url'], $title, $utm['utm_source'],$utm['utm_medium'],$utm['utm_campaign'],$utm['utm_content'], $lk['id']]);
  } else {
    $data=$store->readJson(DATA_FILE);
    $row = $data[$slug];
    $row['url'] = $url ?: $row['url'];
    $row['title'] = $title;
    $row['utm_source']=$utm['utm_source']; $row['utm_medium']=$utm['utm_medium'];
    $row['utm_campaign']=$utm['utm_campaign']; $row['utm_content']=$utm['utm_content'];
    $data[$slug]=$row; $store->writeJson(DATA_FILE,$data);
  }
  echo json_encode(['ok'=>true]); exit;
}

if (post('action')==='stats'){
  if (!is_admin()){ echo json_encode(['ok'=>false,'error'=>'forbidden']); exit; }
  header('Content-Type: application/json; charset=UTF-8');
  $slug = preg_replace('~[^a-z0-9]~i','', post('slug'));
  $lk = $store->getBySlug($slug);
  if(!$lk){ echo json_encode(['ok'=>false]); exit; }
  if ($store->useSqlite){
    $total = (int)$store->pdo->query("SELECT COUNT(*) FROM hits WHERE link_id=".$store->pdo->quote($lk['id']))->fetchColumn();
    $uni = 0;
    try{
      $uni = (int)$store->pdo->query("SELECT COUNT(DISTINCT uid) FROM hits WHERE link_id=".$store->pdo->quote($lk['id']))->fetchColumn();
    }catch(Throwable $e){ $uni = 0; }
    $st=$store->pdo->prepare('SELECT ts,ip,ref,lang,sw,sh,platform,os,browser,country,city FROM hits WHERE link_id=? ORDER BY id DESC LIMIT 50');
    $st->execute([$lk['id']]); $recent=$st->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['ok'=>true,'data'=>['total'=>$total,'unique'=>$uni,'recent'=>$recent]]); exit;
  } else {
    $hits = $store->readJson(HITS_FILE); $arr=$hits[$slug]??[];
    $total = count($arr);
    $uids = []; foreach ($arr as $x) { $uids[] = isset($x['uid']) ? $x['uid'] : ''; }
    $uni = count(array_unique($uids));
    $recent = array_slice(array_reverse($arr),0,50);
    echo json_encode(['ok'=>true,'data'=>['total'=>$total,'unique'=>$uni,'recent'=>$recent]]); exit;
  }
}

$base = base_url();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width,initial-scale=1" />
<title>QR Generator & Tracker</title>
<link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
<style>
:root{ --bg:#0b0c10; --card:#0f1117; --ink:#e6e6e6; --muted:#a6aabb; --line:#1f2533; --accent:#4f79ff; --ok:#37c77b }
*{box-sizing:border-box} html,body{height:100%} body{margin:0;background:var(--bg);color:var(--ink);font-family:-apple-system,system-ui,Segoe UI,Roboto,Helvetica,Arial,sans-serif}
.wrap{max-width:1040px;margin:0 auto;padding:16px}
.header{position:sticky;top:0;z-index:10;background:rgba(11,12,16,.8);backdrop-filter:saturate(140%) blur(8px);border-bottom:1px solid var(--line)}
.bar{display:flex;justify-content:space-between;align-items:center;min-height:64px}
.logo{font-weight:800;letter-spacing:.3px}
.card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:14px}
.grid{display:grid;grid-template-columns:1fr;gap:10px}
@media(min-width:720px){ .grid{grid-template-columns:1.6fr .4fr} }
input,select{width:100%;padding:12px;border-radius:10px;border:1px solid #2a2f3d;background:#0f1117;color:var(--ink)}
input:disabled,select:disabled{opacity:.6;cursor:not-allowed}
.generator-layout{display:grid;gap:18px}
@media(min-width:960px){ .generator-layout{grid-template-columns:1.25fr .75fr} }
.generator-form{display:flex;flex-direction:column;gap:12px}
.generator-form .rowed{display:flex;gap:8px;flex-wrap:wrap}
.generator-form .rowed > *{flex:1 1 0}
.generator-form .rowed .tight{flex:0 0 160px}
.generator-form .rowed .tiny{flex:0 0 120px}
.generator-form .rowed .mini{flex:0 0 110px}
.utm-group{display:flex;flex-direction:column;gap:8px;margin-top:4px}
.utm-group .rowed{margin-top:0}
.option-line{display:flex;align-items:center;gap:10px}
.option-line label{flex:1}
.preview-card{display:flex;flex-direction:column;gap:12px}
.preview-box{display:flex;align-items:center;justify-content:center;min-height:260px;border-radius:12px;background:#fff;padding:18px;transition:background .2s ease}
.preview-box[data-bg="dark"]{background:#040507}
.preview-inner canvas,.preview-inner img,.preview-inner svg{max-width:100%;height:auto}
.preview-inner{display:flex;align-items:center;justify-content:center;width:100%}
.preview-bg-toggle{display:flex;justify-content:flex-end;gap:8px}
.preview-dot{width:18px;height:18px;border-radius:50%;border:1px solid var(--line);cursor:pointer;opacity:.7;display:inline-flex;align-items:center;justify-content:center}
.preview-dot.is-active{opacity:1;outline:2px solid var(--accent)}
.preview-dot.dark{background:#000}
.preview-dot.light{background:#fff}
.preview-helper{display:flex;justify-content:space-between;align-items:center;font-size:12px;color:var(--muted)}
.btn-row{display:flex;justify-content:flex-end;gap:8px;margin-top:4px}
.btn-row .push-left{margin-right:auto}
.btn{appearance:none;border:none;border-radius:10px;padding:12px 16px;font-weight:700;cursor:pointer;background:var(--accent);color:#fff}
.btn.ghost{background:#1a1d27}
.row{display:grid;grid-template-columns:72px 1fr 120px 220px;gap:10px;align-items:center;padding:10px;border-radius:12px;background:#111319;margin-bottom:8px}
.row .actions{display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end}
.qrthumb{width:60px;height:60px;background:#fff;border-radius:8px;display:flex;align-items:center;justify-content:center;overflow:hidden}
.qrthumb img{width: 100%; height: 100%}
.badge{background:#1a1d27;border:1px solid var(--line);border-radius:999px;padding:6px 10px;font-size:12px}
.qrbox{display:flex;align-items:center;justify-content:center;background:#fff;border-radius:12px;min-height:220px}
.small{font-size:12px;color:var(--muted)}
/* slide-over */
.panel{position:fixed;top:0;right:-420px;width:420px;max-width:100%;height:100%;background:#0f1117;border-left:1px solid var(--line);box-shadow:-6px 0 24px rgba(0,0,0,.35);transition:right .25s ease;z-index:50}
.panel.show{right:0}
.panel .head{display:flex;justify-content:space-between;align-items:center;padding:12px 14px;border-bottom:1px solid var(--line)}
.panel .body{padding:14px}
.panel .body a.shortlink{color:#fff;text-decoration:underline}
.hit{display:flex;justify-content:space-between;gap:8px;padding:8px 10px;border:1px solid var(--line);border-radius:10px;margin-bottom:8px}
</style>
<script>
(function(){
  const s=document.createElement('script');
  s.src='https://cdn.jsdelivr.net/npm/qr-code-styling@1.6.0/lib/qr-code-styling.js';
  s.crossOrigin='anonymous';
  s.onerror=function(){
    const fallback=document.createElement('script');
    fallback.src='https://unpkg.com/qr-code-styling@1.6.0/lib/qr-code-styling.js';
    fallback.crossOrigin='anonymous';
    document.head.appendChild(fallback);
  };
  document.head.appendChild(s);
})();
</script>
</head>
<body>
<header class="header">
  <div class="wrap bar">
    <div class="logo">QR Generator</div>
    <div class="small"><?php echo h($base); ?></div>
  </div>
</header>

<main class="wrap">
  <!-- Generator -->
  <div class="card" id="generator">
    <div class="generator-layout">
      <div class="generator-form">
        <div>
          <label class="small" for="inpUrl">Target URL</label>
          <input id="inpUrl" placeholder="https://example.com/..." />
        </div>

        <div class="rowed">
          <div>
            <label class="small" for="inpTitle">Optional title</label>
            <input id="inpTitle" placeholder="Landing name" />
          </div>
        </div>

        <div class="small">QR içeriği: <code><?php echo h($base); ?>?go=SLUG</code> → tıklamalar burada sayılır.</div>

        <div class="utm-group">
          <label class="small" for="utm_source">UTM parametreleri (opsiyonel)</label>
          <div class="rowed">
            <input id="utm_source" placeholder="utm_source" />
            <input id="utm_medium" placeholder="utm_medium" />
          </div>
          <div class="rowed">
            <input id="utm_campaign" placeholder="utm_campaign" />
            <input id="utm_content" placeholder="utm_content" />
          </div>
        </div>

        <div class="option-line">
          <label class="small" for="chkGraphic">Grafik QR</label>
          <input type="checkbox" id="chkGraphic" checked>
        </div>

        <div class="rowed" id="graphicInputs">
          <div class="tight">
            <label class="small" for="colorSingle">Color</label>
            <input type="color" id="colorSingle" value="#111111">
          </div>
          <div class="tiny">
            <label class="small" for="downloadFormat">Format</label>
            <select id="downloadFormat">
              <option value="png">PNG</option>
              <option value="svg">SVG</option>
            </select>
          </div>
          <div class="mini">
            <label class="small" for="pngWidth">PNG genişlik</label>
            <input type="number" id="pngWidth" min="128" max="2048" step="8" value="1024">
          </div>
          <div class="mini">
            <label class="small" for="pngHeight">PNG yükseklik</label>
            <input type="number" id="pngHeight" min="128" max="2048" step="8" value="1024">
          </div>
        </div>

        <div class="btn-row">
          <button type="button" class="btn ghost push-left" id="btnDownload">Download</button>
          <button type="button" class="btn" id="btnGen">Generate</button>
        </div>
      </div>

      <div class="preview-card">
        <div class="preview-helper">
          <span>Önizleme</span>
          <div class="preview-bg-toggle" id="previewToggles">
            <button type="button" class="preview-dot light is-active" data-bg="light" aria-label="Beyaz arka plan"></button>
            <button type="button" class="preview-dot dark" data-bg="dark" aria-label="Siyah arka plan"></button>
          </div>
        </div>
        <div class="preview-box" id="previewBox" data-bg="light">
          <div class="preview-inner" id="preview"></div>
        </div>
      </div>
    </div>
  </div>

  <!-- List -->
  <h3 style="margin:16px 0 8px">Generated QRs</h3>
  <div id="list"></div>
</main>

<!-- Slide-over stats -->
<div class="panel" id="panel">
  <div class="head">
    <div><strong id="p_slug">slug</strong> · <span id="p_total" class="badge">0 hits</span></div>
    <button class="btn ghost" id="p_close">Close</button>
  </div>
  <div class="body">
    <div class="small" id="p_url"></div>
    <div id="p_hits" style="margin-top:10px"></div>
  </div>
</div>

<script>
const $ = s=>document.querySelector(s);
const list = $('#list');
const baseUrl = <?php echo json_encode($base); ?>;
const previewBox = $('#previewBox');
const previewInner = $('#preview');
const graphicToggle = $('#chkGraphic');
const colorInput = $('#colorSingle');
const formatSelect = $('#downloadFormat');
const pngWidthInput = $('#pngWidth');
const pngHeightInput = $('#pngHeight');
const downloadBtn = $('#btnDownload');
const urlInput = $('#inpUrl');
const titleInput = $('#inpTitle');
const utmSourceInput = $('#utm_source');
const utmMediumInput = $('#utm_medium');
const utmCampaignInput = $('#utm_campaign');
const utmContentInput = $('#utm_content');
const previewToggles = document.getElementById('previewToggles');

const DEFAULT_PREVIEW_SIZE = 320;
let qrStyler = null;
let qrReady = false;
let currentPreviewSize = DEFAULT_PREVIEW_SIZE;
let currentColor = '#111111';
let currentData = '';
let previewOverride = null;
let qrRetryTimer = null;

function clampNumber(val, min, max, fallback){
  const num = Number(val);
  if (!Number.isFinite(num)) return fallback;
  if (num < min) return min;
  if (num > max) return max;
  return num;
}

function ensureQrStyler(){
  if (qrStyler) return true;
  if (!window.QRCodeStyling) return false;
  qrStyler = new QRCodeStyling({
    width: DEFAULT_PREVIEW_SIZE,
    height: DEFAULT_PREVIEW_SIZE,
    type: 'canvas',
    data: 'https://example.com',
    margin: 8,
    dotsOptions: { type: 'dots', color: currentColor },
    backgroundOptions: { color: '#ffffff' },
    cornersSquareOptions: { type: 'extra-rounded', color: currentColor },
    cornersDotOptions: { type: 'dot', color: currentColor }
  });
  qrReady = true;
  return true;
}

function buildStyleOptions(data, color, width, height){
  return {
    width,
    height,
    data,
    margin: 8,
    dotsOptions: { type: 'dots', color },
    backgroundOptions: { color: '#ffffff' },
    cornersSquareOptions: { type: 'extra-rounded', color },
    cornersDotOptions: { type: 'dot', color }
  };
}

function updateGraphicFieldStates(){
  if (!graphicToggle) return;
  const isGraphic = graphicToggle.checked;
  const libUsable = isGraphic && qrReady && !!qrStyler;
  if (colorInput) colorInput.disabled = !isGraphic;
  if (formatSelect) formatSelect.disabled = !isGraphic;
  const wantsPng = isGraphic && formatSelect && formatSelect.value === 'png';
  if (pngWidthInput) pngWidthInput.disabled = !wantsPng;
  if (pngHeightInput) pngHeightInput.disabled = !wantsPng;
  if (downloadBtn){
    downloadBtn.disabled = !libUsable;
    if (downloadBtn.disabled){
      downloadBtn.title = 'Grafik QR aktif olduğunda indirilebilir';
    } else {
      downloadBtn.removeAttribute('title');
    }
  }
}

function updatePreview(){
  if (!previewInner) return;
  const isGraphic = graphicToggle ? graphicToggle.checked : false;
  const color = colorInput ? (colorInput.value || '#111111') : '#111111';
  const fallback = baseUrl ? baseUrl : 'https://example.com';
  const rawUrl = urlInput ? urlInput.value.trim() : '';
  const data = previewOverride ? previewOverride : (rawUrl || fallback);

  currentColor = color;
  currentData = data;

  if (isGraphic && ensureQrStyler()){
    qrReady = true;
    previewInner.innerHTML = '';
    qrStyler.append(previewInner);
    const opts = buildStyleOptions(data, color, DEFAULT_PREVIEW_SIZE, DEFAULT_PREVIEW_SIZE);
    qrStyler.update(opts);
    currentPreviewSize = DEFAULT_PREVIEW_SIZE;
  } else {
    previewInner.innerHTML = '';
    const size = DEFAULT_PREVIEW_SIZE;
    const img = new Image();
    img.decoding = 'async';
    img.src = 'https://api.qrserver.com/v1/create-qr-code/?size=' + size + 'x' + size + '&data=' + encodeURIComponent(data);
    img.alt = 'QR Preview';
    img.style.maxWidth = '100%';
    img.style.height = 'auto';
    previewInner.appendChild(img);
  }

  if (isGraphic && !qrReady && !qrRetryTimer){
    qrRetryTimer = setTimeout(()=>{ qrRetryTimer = null; updatePreview(); }, 700);
  }

  updateGraphicFieldStates();
}

function triggerDownload(blobOrUrl, filename){
  if (blobOrUrl instanceof Blob){
    const url = URL.createObjectURL(blobOrUrl);
    const a = document.createElement('a');
    a.href = url; a.download = filename;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(()=>URL.revokeObjectURL(url), 1500);
  } else {
    const a = document.createElement('a');
    a.href = blobOrUrl; a.download = filename;
    document.body.appendChild(a); a.click(); a.remove();
  }
}

function blobToDataURL(blob){
  return new Promise((resolve,reject)=>{
    const reader = new FileReader();
    reader.onload = ()=>resolve(reader.result);
    reader.onerror = reject;
    reader.readAsDataURL(blob);
  });
}

async function downloadGraphic(ev){
  if (ev) ev.preventDefault();
  if (!graphicToggle || !graphicToggle.checked){ alert('Grafik QR kapalı.'); return; }
  if (!ensureQrStyler()){ alert('Grafik QR hazır değil.'); return; }
  const data = previewOverride ? previewOverride : (urlInput ? urlInput.value.trim() : '') || (baseUrl || 'https://example.com');
  const color = colorInput ? (colorInput.value || '#111111') : '#111111';
  const fmt = formatSelect ? formatSelect.value : 'png';

  try{
    if (fmt === 'svg'){
      const opts = buildStyleOptions(data, color, currentPreviewSize, currentPreviewSize);
      qrStyler.update(opts);
      const blob = await qrStyler.getRawData('svg');
      triggerDownload(blob, 'qr.svg');
    } else {
      const width = clampNumber(pngWidthInput ? pngWidthInput.value : 1024, 128, 2048, 1024);
      const height = clampNumber(pngHeightInput ? pngHeightInput.value : 1024, 128, 2048, 1024);
      const prevOpts = buildStyleOptions(currentData, currentColor, currentPreviewSize, currentPreviewSize);
      const exportOpts = buildStyleOptions(data, color, width, height);
      qrStyler.update(exportOpts);
      const blob = await qrStyler.getRawData('png');
      triggerDownload(blob, `qr-${width}x${height}.png`);
      qrStyler.update(prevOpts);
    }
  } catch(err){
    console.error(err);
    alert('İndirme sırasında bir hata oluştu.');
  }
}

async function downloadSvgForList(slug, shortUrl, styleJson){
  const fallbackShort = shortUrl || ((baseUrl || '') + '?go=' + slug);
  const fallbackUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=1024x1024&format=svg&data=' + encodeURIComponent(fallbackShort);
  const fileName = `qr-${slug}.svg`;

  if (!styleJson){
    triggerDownload(fallbackUrl, fileName);
    return;
  }

  if (!window.QRCodeStyling){
    triggerDownload(fallbackUrl, fileName);
    return;
  }

  try{
    const cfg = JSON.parse(styleJson);
    const color = cfg.color || '#111111';
    const background = cfg.background || '#ffffff';
    const dotsType = cfg.dotsType || 'square';
    const cornersSq = cfg.cornersSquareType || 'square';
    const cornersDot = cfg.cornersDotType || 'square';

    const temp = new QRCodeStyling({
      width: 1024,
      height: 1024,
      type: 'canvas',
      data: fallbackShort,
      margin: 8,
      dotsOptions: { type: dotsType, color },
      backgroundOptions: { color: background },
      cornersSquareOptions: { type: cornersSq, color },
      cornersDotOptions: { type: cornersDot, color }
    });

    const blob = await temp.getRawData('svg');
    triggerDownload(blob, fileName);
  } catch(err){
    console.warn('SVG export fallback', err);
    triggerDownload(fallbackUrl, fileName);
  }
}

async function saveGraphicResult(slug, shortUrl, color){
  if (!graphicToggle || !graphicToggle.checked) return;
  if (!ensureQrStyler()) return;
  const prevOpts = buildStyleOptions(shortUrl, color, currentPreviewSize, currentPreviewSize);
  const exportOpts = buildStyleOptions(shortUrl, color, 1024, 1024);
  try{
    qrStyler.update(exportOpts);
    const blob = await qrStyler.getRawData('png');
    const dataUrl = await blobToDataURL(blob);
    const stylePayload = JSON.stringify({
      data: shortUrl,
      color,
      dotsType: 'dots',
      cornersSquareType: 'extra-rounded',
      cornersDotType: 'dot',
      background: '#ffffff'
    });
    const sf = new FormData();
    sf.append('action','save_image');
    sf.append('slug', slug);
    sf.append('data_url', dataUrl);
    sf.append('style_json', stylePayload);
    const resp = await fetch(location.href,{method:'POST',body:sf});
    const out = await resp.json().catch(()=>({ok:false}));
    if(!out.ok){ console.warn('save_image failed', out.error); }
  } catch(err){
    console.warn('Grafik QR kaydedilemedi', err);
  } finally {
    qrStyler.update(prevOpts);
  }
}

async function createLink(ev){
  if (ev) ev.preventDefault();
  if (!urlInput){ alert('Form erişilemiyor'); return; }
  const originalUrl = urlInput.value.trim();
  if (!originalUrl){ alert('URL required'); return; }
  const title = titleInput ? titleInput.value.trim() : '';
  const color = colorInput ? (colorInput.value || '#111111') : '#111111';
  const utm = {
    utm_source: utmSourceInput ? utmSourceInput.value.trim() : '',
    utm_medium: utmMediumInput ? utmMediumInput.value.trim() : '',
    utm_campaign: utmCampaignInput ? utmCampaignInput.value.trim() : '',
    utm_content: utmContentInput ? utmContentInput.value.trim() : '',
  };

  const f = new FormData();
  f.append('action','create');
  f.append('url', originalUrl);
  f.append('title', title);
  Object.entries(utm).forEach(([k,v])=>f.append(k,v));

  const r = await fetch(location.href, {method:'POST', body:f});
  const o = await r.json().catch(()=>({ok:false}));
  if(!o.ok){ alert((o && o.error) || 'Error'); return; }

  const slug = o.slug;
  const shortUrl = (baseUrl || '') + '?go=' + slug;
  previewOverride = shortUrl;
  updatePreview();

  if (graphicToggle && graphicToggle.checked){
    await saveGraphicResult(slug, shortUrl, color);
  }

  urlInput.value='';
  if (titleInput) titleInput.value='';
  if (utmSourceInput) utmSourceInput.value='';
  if (utmMediumInput) utmMediumInput.value='';
  if (utmCampaignInput) utmCampaignInput.value='';
  if (utmContentInput) utmContentInput.value='';
  previewOverride = shortUrl;
  updatePreview();

  await loadList();
  openStats(slug);
}

async function loadList(){
  const f=new FormData(); f.append('action','list');
  const r=await fetch(location.href,{method:'POST',body:f});
  const o=await r.json();
  if(!o.ok){ list.textContent='Error loading'; return; }

  const base = o.base;
  const isAdmin = !!o.isAdmin;
  const gen = document.getElementById('generator');
  if (gen) gen.style.display = isAdmin ? '' : 'none';

  list.innerHTML='';
  o.rows.forEach(row=>{
    const short = base + '?go=' + row.slug;
    const utmBadges = ['utm_source','utm_medium','utm_campaign','utm_content']
      .map(k => row[k] ? `<span class="badge">${k.replace('utm_','')}: ${escapeHtml(row[k])}</span>` : '')
      .join(' ');

    const thumbHTML = row.img
      ? `<img src="${escapeHtml(row.img)}" alt="qr" />`
      : `<img data-qr="${short}" alt="qr" />`;

    const div = document.createElement('div');
    div.className = 'row';
    div.innerHTML = `
      <div class="qrthumb">${thumbHTML}</div>
      <div class="small" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
        <a href="${short}" target="_blank" style="color:#fff;text-decoration:underline">${escapeHtml(row.url)}</a>
        ${row.title?`<div class="small" style="opacity:.8">${escapeHtml(row.title)}</div>`:''}
        <div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap">${utmBadges}</div>
      </div>
      <div><code>${row.slug}</code></div>
      <div class="actions">
        <button class="btn" data-stats="${row.slug}" data-img="${row.img ? escapeHtml(row.img) : ''}">Stats</button>
        <button class="btn ghost" data-svg="${row.slug}">SVG</button>
        <button class="btn ghost" data-edit="${row.slug}">Edit</button>
        <button class="btn ghost" data-del="${row.slug}">Delete</button>
      </div>
    `;
    list.appendChild(div);

    const svgBtn = div.querySelector('button[data-svg]');
    if (svgBtn){
      svgBtn.dataset.short = short;
      if (row.style_json){ svgBtn.dataset.style = row.style_json; }
      if (row.img && !row.style_json){ svgBtn.dataset.img = row.img; }
    }
  });

  if (!list._wired){
    list.addEventListener('click', async (e)=>{
      const btn = e.target.closest('button[data-stats],button[data-edit],button[data-del],button[data-svg]');
      if (!btn) return;

      if (btn.hasAttribute('data-svg')) {
        const slug = btn.getAttribute('data-svg');
        const shortUrl = btn.dataset.short || '';
        const styleJson = btn.dataset.style || '';
        await downloadSvgForList(slug, shortUrl, styleJson);
        return;
      }

      const slug = btn.getAttribute('data-stats') || btn.getAttribute('data-edit') || btn.getAttribute('data-del');
      const imgPath = btn.getAttribute('data-img') || '';

      if (btn.hasAttribute('data-stats')) {
        openStats(slug, imgPath);
        return;
      }

      if (btn.hasAttribute('data-del')) {
        if(!confirm('Silinsin mi?')) return;
        const f=new FormData(); f.append('action','delete'); f.append('slug', slug);
        const r=await fetch(location.href,{method:'POST',body:f}); const o=await r.json();
        if(!o.ok){ alert(o.error||'Error'); return; }
        loadList(); return;
      }

      if (btn.hasAttribute('data-edit')) {
        const url = prompt('Yeni URL (boş = değişmesin):','');
        const title = prompt('Başlık:','');
        const utm_source = prompt('utm_source:','');
        const utm_medium = prompt('utm_medium:','');
        const utm_campaign = prompt('utm_campaign:','');
        const utm_content = prompt('utm_content:','');
        const f=new FormData();
        f.append('action','update'); f.append('slug',slug);
        if (url) f.append('url',url);
        f.append('title', title||'');
        f.append('utm_source', utm_source||'');
        f.append('utm_medium', utm_medium||'');
        f.append('utm_campaign', utm_campaign||'');
        f.append('utm_content', utm_content||'');
        const r=await fetch(location.href,{method:'POST',body:f}); const o=await r.json();
        if(!o.ok){ alert(o.error||'Error'); return; }
        loadList();
      }
    });
    list._wired = true;
  }

  list.querySelectorAll('img[data-qr]').forEach(img=>{
    const text = img.getAttribute('data-qr');
    const url = 'https://api.qrserver.com/v1/create-qr-code/?size=60x60&data=' + encodeURIComponent(text);
    img.src = url;
  });
}

function escapeHtml(s){ const d=document.createElement('div'); d.textContent=s; return d.innerHTML; }

async function openStats(slug, imagePath = '') {
  const f = new FormData();
  f.append('action','stats');
  f.append('slug', slug);

  const r = await fetch(location.href, { method:'POST', body:f });
  const o = await r.json();
  if (!o.ok) { alert('Error'); return; }

  $('#p_total').textContent = (o.data.total||0) + ' hits · ' + (o.data.unique||0) + ' unique';
  $('#p_slug').textContent = slug;

  const old = document.querySelector('.panel .body .qrbox');
  if (old) old.remove();

  const bigBox = document.createElement('div');
  bigBox.className = 'qrbox';
  bigBox.style.marginBottom = '10px';
  const bigImg = document.createElement('img');
  bigImg.alt = 'QR';
  bigImg.style.maxWidth = '100%';
  bigImg.style.height = 'auto';
  bigBox.appendChild(bigImg);

  const hitsBox = $('#p_hits');
  hitsBox.parentNode.insertBefore(bigBox, hitsBox);

  const base = <?php echo json_encode($base); ?>;
  const shortUrl = `${base}?go=${slug}`;
  $('#p_url').innerHTML = `<a class="shortlink" href="${shortUrl}" target="_blank">${shortUrl}</a>`;

  if (imagePath) {
    bigImg.src = imagePath;
    bigImg.style.cursor='pointer';
    bigImg.onclick = ()=>{
      const a=document.createElement('a');
      a.href=imagePath; a.download=`qr-${slug}.png`; a.click();
    };
  } else {
    const imgUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=320x320&data=' + encodeURIComponent(shortUrl);
    bigImg.src = imgUrl;
    bigImg.style.cursor='pointer';
    bigImg.onclick = ()=>{
      const a=document.createElement('a');
      a.href=imgUrl; a.download=`qr-${slug}.png`; a.click();
    };
  }

  hitsBox.innerHTML = '';
  (o.data.recent||[]).forEach(h=>{
    const row = document.createElement('div'); row.className='hit';
    row.innerHTML = `<div>
      <div>${h.ts} · ${escapeHtml(h.country||'')}${h.city?(' / '+escapeHtml(h.city)) : ''}</div>
      <div class="small">${escapeHtml(h.ref||'')}</div>
      <div class="small">${escapeHtml(h.platform||'')} · ${escapeHtml(h.os||'')} · ${escapeHtml(h.browser||'')} · ${escapeHtml(h.lang||'')}</div>
      <div class="small">${h.sw||''}×${h.sh||''} px</div>
    </div>
    <div class="small" style="text-align:right">${h.ip||''}</div>`;
    hitsBox.appendChild(row);
  });

  $('#panel').classList.add('show');
}

$('#p_close').addEventListener('click', ()=>$('#panel').classList.remove('show'));
if (downloadBtn) downloadBtn.addEventListener('click', downloadGraphic);
if (graphicToggle) graphicToggle.addEventListener('change', ()=>{ if (!graphicToggle.checked) previewOverride = null; updatePreview(); });
if (colorInput) colorInput.addEventListener('input', updatePreview);
if (formatSelect) formatSelect.addEventListener('change', ()=>{ updateGraphicFieldStates(); });
if (pngWidthInput) pngWidthInput.addEventListener('blur', ()=>{ if (!pngWidthInput.value) pngWidthInput.value = '1024'; });
if (pngHeightInput) pngHeightInput.addEventListener('blur', ()=>{ if (!pngHeightInput.value) pngHeightInput.value = '1024'; });
if (urlInput) urlInput.addEventListener('input', ()=>{ if (previewOverride) previewOverride = null; updatePreview(); });
if (previewToggles){
  previewToggles.addEventListener('click', e=>{
    const btn = e.target.closest('.preview-dot');
    if (!btn) return;
    const mode = btn.getAttribute('data-bg');
    if (previewBox){
      previewBox.setAttribute('data-bg', mode);
    }
    previewToggles.querySelectorAll('.preview-dot').forEach(dot=>{
      dot.classList.toggle('is-active', dot === btn);
    });
  });
}

$('#btnGen').addEventListener('click', createLink);
if (downloadBtn) downloadBtn.disabled = true;
updateGraphicFieldStates();
updatePreview();
setTimeout(updatePreview, 800);
loadList();
</script>
</body>
</html>
