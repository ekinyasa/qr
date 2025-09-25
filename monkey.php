<?php
// monkey.php – Grafik QR UI (backend = index.php)
// - "Generate (kayıt)" kısa linki index.php'ye POST ederek oluşturur
// - qr-code-styling ile anlık stili PNG export eder ve index.php?action=save_image ile kaydeder
error_reporting(0);
$base = rtrim(((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off')?'https':'http').'://'.$_SERVER['HTTP_HOST'].rtrim(dirname($_SERVER['SCRIPT_NAME']),'/'),'/').'/';
?>
<!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>QR (Graphics)</title>
<style>
  :root{--bg:#0b0c10;--card:#0f1117;--ink:#e6e6e6;--muted:#a6aabb;--line:#1f2533;--accent:#4f79ff}
  *{box-sizing:border-box} body{margin:0;background:var(--bg);color:var(--ink);font-family:system-ui,Segoe UI,Roboto,Helvetica,Arial}
  .wrap{max-width:1000px;margin:0 auto;padding:16px}
  .grid{display:grid;grid-template-columns:1fr 320px;gap:16px}
  .card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:14px}
  label{font-size:12px;color:var(--muted);display:block;margin-bottom:6px}
  input,select{width:100%;padding:10px;border-radius:10px;border:1px solid #2a2f3d;background:#0f1117;color:var(--ink);margin-bottom:10px}
  .row{display:grid;grid-template-columns:1fr 1fr;gap:10px}
  .btn{appearance:none;border:none;border-radius:10px;padding:11px 14px;font-weight:700;cursor:pointer;background:var(--accent);color:#fff}
  .btn.ghost{background:#1a1d27}
  .preview{display:flex;align-items:center;justify-content:center;background:#fff;border-radius:12px;min-height:320px}
  .note{font-size:12px;color:var(--muted)}
</style>

<!-- qr-code-styling (2 CDN dene; biri düşerse diğeri) -->
<script>
(function(){
  var s=document.createElement('script');
  s.src='https://cdn.jsdelivr.net/npm/qr-code-styling@1.6.0/lib/qr-code-styling.js';
  s.crossOrigin='anonymous';
  s.onerror=function(){
    var s2=document.createElement('script');
    s2.src='https://unpkg.com/qr-code-styling@1.6.0/lib/qr-code-styling.js';
    s2.crossOrigin='anonymous';
    document.head.appendChild(s2);
  };
  document.head.appendChild(s);
})();
</script>
</head>
<body>
<div class="wrap">
  <h2 style="margin:6px 0 14px">Graphic QR Generator</h2>

  <div class="grid">
    <!-- Sol: Kontroller -->
    <div class="card">
      <label>Target URL</label>
      <input id="url" placeholder="https://example.com/..." />

      <div class="row">
        <div>
          <label>Önizleme Boyutu (px)</label>
          <input id="previewSize" type="number" min="160" max="640" step="10" value="320">
        </div>
        <div>
          <label>Modül Şekli</label>
          <select id="dotsType">
            <option value="square">square</option>
            <option value="dots">dots</option>
            <option value="rounded">rounded</option>
            <option value="classy">classy</option>
            <option value="classy-rounded">classy-rounded</option>
            <option value="extra-rounded">extra-rounded</option>
          </select>
        </div>
      </div>

      <div class="row">
        <div>
          <label>Önplan Renk</label>
          <input id="color" type="color" value="#111111">
        </div>
        <div>
          <label>Arkaplan</label>
          <input id="bg" type="color" value="#ffffff">
        </div>
      </div>
      
      <!-- Köşe (finder) stilleri -->
      <div class="row">
        <div>
          <label>Köşe Karesi (Finder) Tipi</label>
          <select id="cornersType">
            <option value="square">square</option>
            <option value="extra-rounded">extra-rounded</option>
          </select>
        </div>
        <div>
          <label>Köşe Karesi Rengi</label>
          <input id="cornersColor" type="color" value="#111111">
        </div>
      </div>

      <div class="row">
        <div>
          <label>Köşe İçi Nokta Tipi</label>
          <select id="cornersDotType">
            <option value="square">square</option>
            <option value="dot">dot</option>
          </select>
        </div>
        <div>
          <label>Köşe İçi Nokta Rengi</label>
          <input id="cornersDotColor" type="color" value="#111111">
        </div>
      </div>

      <!-- Noktalar için gradient -->
      <div class="row">
        <div>
          <label>Nokta (modules) Gradient</label>
          <select id="dotsGradient">
            <option value="none">none</option>
            <option value="linear">linear</option>
            <option value="radial">radial</option>
          </select>
        </div>
        <div>
          <label>Linear Gradient Rotasyonu (0–180)</label>
          <input id="gradRotation" type="number" min="0" max="180" step="5" value="0">
        </div>
      </div>

      <div class="row">
        <div>
          <label>Gradient Başlangıç</label>
          <input id="gradStart" type="color" value="#111111">
        </div>
        <div>
          <label>Gradient Bitiş</label>
          <input id="gradEnd" type="color" value="#4f79ff">
        </div>
      </div>

      <!-- Şeffaf arkaplan -->
      <div class="row">
        <div style="display:flex;align-items:center;gap:8px">
          <input id="bgTransparent" type="checkbox">
          <label for="bgTransparent" style="margin:0">Arkaplan Şeffaf</label>
        </div>
      </div>

      <div class="row">
        <div>
          <label>Logo (URL, opsiyonel)</label>
          <input id="logoUrl" placeholder="https://.../logo.png">
        </div>
        <div>
          <label>Logo Ölçek (0.1–0.5)</label>
          <input id="logoScale" type="number" step="0.05" min="0.1" max="0.5" value="0.25">
        </div>
      </div>

      <div class="row">
        <div>
          <label>İndir Formatı</label>
          <select id="fmt">
            <option value="png">PNG</option>
            <option value="svg">SVG</option>
          </select>
        </div>
        <div>
          <label>PNG Çıkış Boyutu (WxH)</label>
          <div class="row" style="grid-template-columns:1fr 1fr">
            <input id="outW" type="number" min="128" max="2048" step="8" value="1024" title="Genişlik">
            <input id="outH" type="number" min="128" max="2048" step="8" value="1024" title="Yükseklik">
          </div>
          <div class="note">Yalnızca PNG için aktif</div>
        </div>
      </div>

      <div class="row">
        <button class="btn" id="btnDownload">İndir</button>
        <button class="btn ghost" id="btnCreate">Generate (kayıt)</button>
      </div>
      <div class="note" style="margin-top:6px">
        “Generate (kayıt)” kısa link üretir ve mevcut stil ile PNG’yi kaydeder (index listesi & stats görseli güncellenir).
      </div>
    </div>

    <!-- Sağ: Önizleme -->
    <div class="card">
      <div id="preview" class="preview"></div>
    </div>
  </div>
</div>

<script>
const $ = s=>document.querySelector(s);
const base = <?php echo json_encode($base); ?>; // /Qr/ yolu

let qr = null;
let qrReady = false;
let currentSlug = null;

// QR bileşenini (varsa) başlat
function initQr(size){
  if (!window.QRCodeStyling){ qrReady = false; return; }
  qrReady = true;
  if (qr) return;
  qr = new QRCodeStyling({
    width: size, height: size,
    type: "canvas",
    data: "https://example.com",
    margin: 8,
    image: "",
    imageOptions: { crossOrigin: "anonymous", margin: 4, imageSize: 0.45 }, // bazı sürümlerde 'scale' adıyla
    dotsOptions: { type: "square", color: "#111111" },
    backgroundOptions: { color: "#ffffff" },
    cornersSquareOptions: { type: "square", color: "#111111" },
    cornersDotOptions: { type: "square", color: "#111111" }
  });
  $("#preview").innerHTML="";
  qr.append($("#preview"));
}

// Önizlemeyi güncelle
function updatePreview(){
  const size = +$("#previewSize").value || 320;
  initQr(size);

  const data = $("#url").value.trim() || "https://example.com";
  const dotsType = $("#dotsType").value;
  const color = $("#color").value;
  const bg = $("#bg").value;
  const bgTransparent = $("#bgTransparent").checked;

  const logo = $("#logoUrl").value.trim();
  const logoScale = Math.max(0.1, Math.min(0.5, +$("#logoScale").value || 0.25));

  // Köşe ayarları
  const cornersType     = $("#cornersType").value;
  const cornersColor    = $("#cornersColor").value;
  const cornersDotType  = $("#cornersDotType").value;
  const cornersDotColor = $("#cornersDotColor").value;

  // Dots gradient
  const gradMode    = $("#dotsGradient").value; // none | linear | radial
  const gradStart   = $("#gradStart").value;
  const gradEnd     = $("#gradEnd").value;
  const gradRotDeg  = Math.max(0, Math.min(180, +$("#gradRotation").value || 0));

  // DotsOptions
  const dotsOptions = { type: dotsType, color };
  if (gradMode !== "none") {
    dotsOptions.gradient = {
      type: gradMode,
      rotation: gradMode === 'linear' ? (gradRotDeg * Math.PI / 180) : 0,
      colorStops: [
        { offset: 0, color: gradStart },
        { offset: 1, color: gradEnd }
      ]
    };
  } else {
    dotsOptions.gradient = null;
  }

  // Arkaplan
  const backgroundOptions = {
    color: bgTransparent ? "transparent" : bg
  };
  $("#bg").disabled = bgTransparent;

  if (qrReady){
    qr.update({
      width: size, height: size,
      data,
      dotsOptions,
      backgroundOptions,
      image: logo || "",
      imageOptions: { margin: 4, crossOrigin: "anonymous", imageSize: logo ? logoScale : 0 },
      cornersSquareOptions: { type: cornersType, color: cornersColor },
      cornersDotOptions:    { type: cornersDotType, color: cornersDotColor }
    });
  }else{
    // Fallback: basit PNG preview
    const img = new Image();
    img.alt = "QR";
    img.style.maxWidth = "100%";
    img.style.height = "auto";
    const url = "https://api.qrserver.com/v1/create-qr-code/?size="+size+"x"+size+"&data="+encodeURIComponent(data);
    $("#preview").innerHTML="";
    $("#preview").appendChild(img);
    img.src = url;
  }
}

// Ayarları JSON olarak çıkar (save_image için)
function collectStyleJson(){
  return JSON.stringify({
    data: $("#url").value.trim(),
    dotsType: $("#dotsType").value,
    color: $("#color").value,
    bg: $("#bg").value,
    bgTransparent: $("#bgTransparent").checked,
    logoUrl: $("#logoUrl").value.trim(),
    logoScale: +$("#logoScale").value || 0.25,
    cornersType: $("#cornersType").value,
    cornersColor: $("#cornersColor").value,
    cornersDotType: $("#cornersDotType").value,
    cornersDotColor: $("#cornersDotColor").value,
    dotsGradient: $("#dotsGradient").value,
    gradRotation: +$("#gradRotation").value || 0,
    gradStart: $("#gradStart").value,
    gradEnd: $("#gradEnd").value
  });
}

// Blob → dataURL
function blobToDataURL(blob){
  return new Promise((resolve,reject)=>{
    const fr = new FileReader();
    fr.onload = ()=>resolve(fr.result);
    fr.onerror = reject;
    fr.readAsDataURL(blob);
  });
}

// PNG/SVG indir (opsiyonel)
async function downloadQr(){
  const fmt = $("#fmt").value;

  if (qrReady){
    if (fmt === "svg"){
      const blob = await qr.getRawData("svg");
      triggerDownload(blob, "qr.svg");
    }else{
      const w = Math.max(128, Math.min(2048, +$("#outW").value || 1024));
      const h = Math.max(128, Math.min(2048, +$("#outH").value || 1024));
      const prev = {width: qr._options.width, height: qr._options.height};
      qr.update({width:w, height:h});
      const blob = await qr.getRawData("png");
      triggerDownload(blob, "qr-"+w+"x"+h+".png");
      qr.update({width: prev.width, height: prev.height});
    }
  }else{
    const w = Math.max(128, Math.min(2048, +$("#outW").value || 1024));
    const h = Math.max(128, Math.min(2048, +$("#outH").value || 1024));
    const url = "https://api.qrserver.com/v1/create-qr-code/?size="+w+"x"+h+"&data="+encodeURIComponent($("#url").value.trim()||"https://example.com");
    const a = document.createElement('a');
    a.href = url; a.download = "qr-"+w+"x"+h+".png";
    document.body.appendChild(a); a.click(); a.remove();
  }
}

// Kısa link generate + stilize PNG kaydet
async function createShort(){
  const target = $("#url").value.trim();
  if (!target) { alert("URL girin"); return; }

  // 1) kısa linki oluştur
  const f = new FormData();
  f.append('action','create');
  f.append('url', target);
  f.append('title',''); // istersen formdan al
  const r = await fetch(base, {method:'POST', body:f});
  const o = await r.json().catch(()=>({ok:false}));
  if (!o.ok){ alert(o.error||"Hata"); return; }

  currentSlug = o.slug;
  const shortUrl = (o.qr || (base+'?go='+o.slug));

  // 2) preview datasını kısa linke çevir (takip için)
  $("#url").value = shortUrl;
  updatePreview();

  // 3) stilize PNG’yi export edip kaydet (CDN yoksa atla)
  if (!qrReady){
    alert("Kısa link oluşturuldu: "+shortUrl+"\nNot: CDN yüklenmediği için stilize PNG kaydı atlandı. index.php sade QR thumb üretir.");
    return;
  }

  try{
    // export: thumb/istatistik için yüksek çözünürlük
    const w = 1024, h = 1024;
    const prev = {width: qr._options.width, height: qr._options.height};
    qr.update({width:w, height:h});
    const blob = await qr.getRawData("png");
    qr.update({width: prev.width, height: prev.height});

    const dataUrl = await blobToDataURL(blob);
    const style_json = collectStyleJson();

    // 4) index.php → save_image
    const sf = new FormData();
    sf.append('action','save_image');
    sf.append('slug', currentSlug);
    sf.append('data_url', dataUrl);
    sf.append('style_json', style_json);

    const sr = await fetch(base, {method:'POST', body:sf});
    const so = await sr.json().catch(()=>({ok:false}));

    if (!so.ok){
      alert("Kısa link üretildi fakat PNG kaydı başarısız: "+(so.error||"bilinmiyor")+"\nLink: "+shortUrl);
      return;
    }

    alert("Hazır! Link: "+shortUrl+"\nPNG kaydedildi. index.php listesi & stats görseli güncel.");

  }catch(err){
    console.error(err);
    alert("Kısa link üretildi fakat PNG export/kayıt sırasında hata oluştu.\nLink: "+shortUrl);
  }
}

// Yardımcı: indirme
function triggerDownload(blobOrUrl, filename){
  if (blobOrUrl instanceof Blob){
    const url = URL.createObjectURL(blobOrUrl);
    const a = document.createElement('a'); a.href=url; a.download=filename;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(()=>URL.revokeObjectURL(url), 1500);
  }else{
    const a = document.createElement('a'); a.href=blobOrUrl; a.download=filename;
    document.body.appendChild(a); a.click(); a.remove();
  }
}

// Event’ler
[
  "url","previewSize",
  "dotsType","color","bg","bgTransparent",
  "logoUrl","logoScale",
  "cornersType","cornersColor","cornersDotType","cornersDotColor",
  "dotsGradient","gradRotation","gradStart","gradEnd"
].forEach(id=>{
  $("#"+id).addEventListener('input', updatePreview);
});

$("#fmt").addEventListener('change', ()=>{
  const png = ($("#fmt").value==="png");
  $("#outW").disabled = !png; $("#outH").disabled = !png;
});
$("#btnDownload").addEventListener('click', downloadQr);
$("#btnCreate").addEventListener('click', createShort);

// İlk yükleme
document.addEventListener('DOMContentLoaded', ()=>{
  $("#outW").disabled = false; $("#outH").disabled = false;
  setTimeout(updatePreview, 150);
});
</script>
</body>
</html>