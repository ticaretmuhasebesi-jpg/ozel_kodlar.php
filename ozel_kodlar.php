<?php
include "../session_kontrol.php";
include "../baglan.php";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['islem'])) {
    header('Content-Type: application/json');
    if ($_POST['islem'] !== 'kodlar_getir') csrf_dogrula();
    $islem = $_POST['islem'];

    // Etiketleri toplu kaydet
    if ($islem === 'etiketler_kaydet') {
        $conn->begin_transaction();
        try {
            for ($i = 1; $i <= 8; $i++) {
                $etiket = trim($_POST['etiket_'.$i] ?? '');
                if ($etiket === '') continue;
                $stmt = $conn->prepare("INSERT INTO tb_ozel_kod_etiketler (firma_id,sinif_no,etiket,aktif_mi,created_at,updated_at) VALUES (?,?,?,1,NOW(),NOW()) ON DUPLICATE KEY UPDATE etiket=?,updated_at=NOW()");
                $stmt->bind_param("iiss", $FIRMA_ID, $i, $etiket, $etiket);
                $stmt->execute();
            }
            $conn->commit();
            echo json_encode(['basari'=>'Özel kod adları kaydedildi.']);
        } catch(Exception $e) {
            $conn->rollback();
            echo json_encode(['hata'=>'Kayıt hatası!']);
        }
        exit;
    }

    // Kod kaydet
    if ($islem === 'kod_kaydet') {
        $sinif_no = intval($_POST['sinif_no'] ?? 0);
        $kod      = strtoupper(trim($_POST['kod'] ?? ''));
        $aciklama = trim($_POST['aciklama'] ?? '');
        if (empty($kod))      { echo json_encode(['hata'=>'Kod zorunludur!']);      exit; }
        if (empty($aciklama)) { echo json_encode(['hata'=>'Açıklama zorunludur!']); exit; }
        $stmt = $conn->prepare("SELECT id FROM tb_ozel_kodlar WHERE firma_id=? AND sinif_no=? AND kod=? LIMIT 1");
        $stmt->bind_param("iis", $FIRMA_ID, $sinif_no, $kod); $stmt->execute();
        if ($stmt->get_result()->num_rows > 0) { echo json_encode(['hata'=>'Bu kod zaten mevcut!']); exit; }
        $stmt = $conn->prepare("INSERT INTO tb_ozel_kodlar (firma_id,sinif_no,kod,aciklama,aktif_mi,kullanici_id,created_at,updated_at) VALUES (?,?,?,?,1,1,NOW(),NOW())");
        $stmt->bind_param("iiss", $FIRMA_ID, $sinif_no, $kod, $aciklama);
        echo $stmt->execute() ? json_encode(['basari'=>'Kod eklendi.','id'=>$conn->insert_id]) : json_encode(['hata'=>'Hata: '.$conn->error]);
        exit;
    }

    // Kod güncelle — cascade
    if ($islem === 'kod_guncelle') {
        $id        = intval($_POST['id']);
        $aciklama  = trim($_POST['aciklama'] ?? '');
        $yeni_kod  = strtoupper(trim($_POST['yeni_kod'] ?? ''));
        if (empty($aciklama)) { echo json_encode(['hata'=>'Açıklama zorunludur!']); exit; }
        if (empty($yeni_kod)) { echo json_encode(['hata'=>'Kod zorunludur!']); exit; }

        $stmt = $conn->prepare("SELECT sinif_no, kod FROM tb_ozel_kodlar WHERE id=? AND firma_id=? LIMIT 1");
        $stmt->bind_param("ii", $id, $FIRMA_ID); $stmt->execute();
        $mevcut = $stmt->get_result()->fetch_assoc();
        if (!$mevcut) { echo json_encode(['hata'=>'Kayıt bulunamadı!']); exit; }

        $eski_kod  = $mevcut['kod'];
        $sinif_no  = $mevcut['sinif_no'];
        $kolon     = 'ozel'.$sinif_no;
        $kod_degisti = ($eski_kod !== $yeni_kod);

        if ($kod_degisti) {
            $stmt = $conn->prepare("SELECT id FROM tb_ozel_kodlar WHERE firma_id=? AND sinif_no=? AND kod=? AND id!=? LIMIT 1");
            $stmt->bind_param("iisi", $FIRMA_ID, $sinif_no, $yeni_kod, $id); $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                echo json_encode(['hata'=>'Bu kod zaten kullanılıyor!']); exit;
            }
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("UPDATE tb_ozel_kodlar SET kod=?,aciklama=?,updated_at=NOW() WHERE id=? AND firma_id=?");
            $stmt->bind_param("ssii", $yeni_kod, $aciklama, $id, $FIRMA_ID);
            $stmt->execute();

            if ($kod_degisti) {
                $tablolar = ['tb_fatura_baslik','tb_cari_hareketler','tb_stok_hareketler','tb_kasa_hareketler','tb_banka_hareketler'];
                foreach ($tablolar as $tablo) {
                    $upd = $conn->prepare("UPDATE $tablo SET $kolon=? WHERE $kolon=? AND firma_id=?");
                    $upd->bind_param("ssi", $yeni_kod, $eski_kod, $FIRMA_ID);
                    $upd->execute();
                }
            }

            $conn->commit();
            $mesajMetin = $kod_degisti
                ? 'Kod güncellendi. Tüm kayıtlarda "'.$eski_kod.'" → "'.$yeni_kod.'" olarak değiştirildi.'
                : 'Açıklama güncellendi.';
            echo json_encode(['basari'=>$mesajMetin]);
        } catch(Exception $e) {
            $conn->rollback();
            echo json_encode(['hata'=>'Güncelleme hatası!']);
        }
        exit;
    }

    // Aktif/Pasif
    if ($islem === 'aktif_pasif') {
        $id    = intval($_POST['id']);
        $aktif = intval($_POST['aktif'] ?? 1);
        $stmt  = $conn->prepare("UPDATE tb_ozel_kodlar SET aktif_mi=?,updated_at=NOW() WHERE id=? AND firma_id=?");
        $stmt->bind_param("iii", $aktif, $id, $FIRMA_ID);
        $mesaj = $aktif ? 'Aktif yapıldı.' : 'Pasif yapıldı.';
        echo $stmt->execute() ? json_encode(['basari'=>$mesaj]) : json_encode(['hata'=>'Hata!']);
        exit;
    }

    // Sil
    if ($islem === 'sil') {
        $id = intval($_POST['id']);
        $stmt = $conn->prepare("SELECT sinif_no, kod FROM tb_ozel_kodlar WHERE id=? AND firma_id=? LIMIT 1");
        $stmt->bind_param("ii", $id, $FIRMA_ID); $stmt->execute();
        $mevcut = $stmt->get_result()->fetch_assoc();
        if (!$mevcut) { echo json_encode(['hata'=>'Kayıt bulunamadı!']); exit; }
        $kolon = 'ozel'.$mevcut['sinif_no'];
        $tablolar = ['tb_fatura_baslik','tb_cari_hareketler','tb_stok_hareketler','tb_kasa_hareketler','tb_banka_hareketler'];
        $toplam = 0;
        foreach ($tablolar as $tbl) {
            $chk = $conn->prepare("SELECT COUNT(*) as adet FROM $tbl WHERE $kolon=? AND firma_id=?");
            $chk->bind_param("si", $mevcut['kod'], $FIRMA_ID); $chk->execute();
            $toplam += intval($chk->get_result()->fetch_assoc()['adet']);
        }
        if ($toplam > 0) {
            echo json_encode(['hata'=>'Bu kod kayıtlarda kullanılıyor, silinemez! Pasif yapabilirsiniz.']); exit;
        }
        $stmt = $conn->prepare("DELETE FROM tb_ozel_kodlar WHERE id=? AND firma_id=?");
        $stmt->bind_param("ii", $id, $FIRMA_ID);
        echo $stmt->execute() ? json_encode(['basari'=>'Silindi.']) : json_encode(['hata'=>'Hata!']);
        exit;
    }

    // Sınıfa ait kodları getir
    if ($islem === 'kodlar_getir') {
        $sinif_no = intval($_POST['sinif_no'] ?? 0);
        $stmt = $conn->prepare("SELECT id,kod,aciklama,aktif_mi FROM tb_ozel_kodlar WHERE firma_id=? AND sinif_no=? ORDER BY kod");
        $stmt->bind_param("ii", $FIRMA_ID, $sinif_no); $stmt->execute();
        echo json_encode($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        exit;
    }

    echo json_encode(['hata'=>'Geçersiz işlem!']); exit;
}

include "../header.php";

$etiketler = [];
$q = $conn->query("SELECT sinif_no,etiket FROM tb_ozel_kod_etiketler WHERE firma_id=$FIRMA_ID ORDER BY sinif_no");
while($r=$q->fetch_assoc()) $etiketler[$r['sinif_no']] = $r['etiket'];

$kodlar = [];
$q = $conn->query("SELECT * FROM tb_ozel_kodlar WHERE firma_id=$FIRMA_ID ORDER BY sinif_no,kod");
while($r=$q->fetch_assoc()) $kodlar[$r['sinif_no']][] = $r;
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="utf-8"><title>Özel Kod Tanımları</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        *{box-sizing:border-box;margin:0;padding:0;}
        body{font-family:Helvetica,Arial,sans-serif;background:#fdf8f4;padding:16px;}
        :root{--bordo:#7f1d1d;--bordo-dk:#991b1b;--krem:#fdf8f4;--krem2:#f5ece3;--border:#e7d5c8;--text:#1c1917;--text2:#78716c;}
        .alan label{font-size:10px;font-weight:800;color:var(--bordo);text-transform:uppercase;letter-spacing:1px;display:block;margin-bottom:4px;}
        .alan input,.alan select{width:100%;padding:7px 10px;border:1.5px solid var(--border);border-radius:7px;font-size:13px;color:var(--text);font-family:Helvetica,Arial,sans-serif;background:#fafaf9;}
        .alan input:focus,.alan select:focus{border-color:var(--bordo);outline:none;background:#fff;}
        .btn{padding:6px 14px;border-radius:7px;font-size:12px;font-weight:700;cursor:pointer;border:none;font-family:Helvetica,Arial,sans-serif;}
        .btn-bordo{background:var(--bordo);color:#fef3c7;} .btn-bordo:hover{background:var(--bordo-dk);}
        .btn-gri{background:var(--krem2);color:var(--text2);border:1px solid var(--border);}
        .btn-duz{background:#fef3c7;color:#92400e;font-size:11px;padding:3px 8px;}
        .mesaj{padding:10px 14px;border-radius:8px;font-size:13px;font-weight:600;margin-bottom:12px;display:none;max-width:1200px;}
        .mesaj.basari{background:#dcfce7;color:#14532d;} .mesaj.hata{background:#fee2e2;color:#991b1b;}
        .tablo-th{font-size:10px;font-weight:800;color:var(--bordo);text-transform:uppercase;letter-spacing:1px;padding:8px 12px;background:var(--krem2);border-bottom:1px solid var(--border);}
        .tablo-td{padding:7px 12px;font-size:13px;border-bottom:1px solid var(--krem2);}
        tr:hover td{background:var(--krem);}
        .badge-a{background:#dcfce7;color:#14532d;font-size:10px;font-weight:700;padding:2px 7px;border-radius:4px;}
        .badge-p{background:#fee2e2;color:#991b1b;font-size:10px;font-weight:700;padding:2px 7px;border-radius:4px;}
        .modal-bg{position:fixed;inset:0;background:rgba(0,0,0,0.3);z-index:50;display:none;align-items:center;justify-content:center;}
        .modal-bg.acik{display:flex;}
        .modal{background:#fff;border-radius:12px;padding:20px;width:320px;border-top:3px solid var(--bordo);box-shadow:0 10px 40px rgba(127,29,29,0.15);}
    </style>
</head>
<body>
<div id="mesaj" class="mesaj"></div>
<?= csrf_input() ?>

<div style="margin-bottom:12px;">
    <a href="#" onclick="if(window.parent && window.parent !== window){ window.parent.postMessage('tanimlar_geri','*'); } else { window.location='/Fifo_Sist_V2/ayarlar/tanimlar.php'; } return false;"
       style="display:inline-flex;align-items:center;gap:6px;padding:6px 14px;background:var(--krem2);border:1px solid var(--border);border-radius:7px;font-size:12px;font-weight:700;color:var(--bordo);text-decoration:none;">
        ← Tanım Ayarları
    </a>
</div>

<div style="display:grid;grid-template-columns:380px 1fr;gap:16px;max-width:1200px;">

    <!-- SOL: ETİKET TANIMLAMA -->
    <div style="background:#fff;border:1px solid var(--border);border-radius:12px;padding:18px;border-top:3px solid var(--bordo);">
        <h3 style="font-size:14px;font-weight:800;color:var(--bordo);margin-bottom:4px;">Özel Kod Adları</h3>
        <p style="font-size:11px;color:var(--text2);margin-bottom:14px;">Faturada görünecek özel kod alanlarını tanımlayın.</p>

        <?php for($i=1;$i<=8;$i++): ?>
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px;">
            <div style="width:24px;height:24px;border-radius:6px;background:var(--bordo);color:#fef3c7;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:800;flex-shrink:0;"><?= $i ?></div>
            <div class="alan" style="flex:1;margin:0;">
                <input type="text" id="et_<?= $i ?>" value="<?= htmlspecialchars($etiketler[$i] ?? '') ?>" placeholder="Özel Kod <?= $i ?> adı" maxlength="50">
            </div>
        </div>
        <?php endfor; ?>
        <button class="btn btn-bordo" style="width:100%;margin-top:6px;" onclick="etiketlerKaydet()">✅ Adları Kaydet</button>
    </div>

    <!-- SAĞ: KOD TANIMLAMA -->
    <div style="background:#fff;border:1px solid var(--border);border-radius:12px;border-top:3px solid var(--bordo);overflow:hidden;">
        <div style="padding:16px;border-bottom:2px solid var(--border);">
            <h3 style="font-size:14px;font-weight:800;color:var(--bordo);margin-bottom:12px;">Kod Tanımla</h3>
            <div style="display:grid;grid-template-columns:1fr 100px 1fr auto;gap:8px;align-items:flex-end;">
                <div class="alan">
                    <label>Kod Grubu</label>
                    <select id="k_sinif" onchange="sinifDegisti()">
                        <?php for($i=1;$i<=8;$i++): ?>
                        <option value="<?= $i ?>"><?= $i ?> — <?= htmlspecialchars($etiketler[$i] ?? 'Özel Kod '.$i) ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="alan">
                    <label>Kod</label>
                    <input type="text" id="k_kod" placeholder="PRJ-A" maxlength="20" style="text-transform:uppercase;">
                </div>
                <div class="alan">
                    <label>Açıklama</label>
                    <input type="text" id="k_aciklama" placeholder="Proje A" maxlength="155" onkeydown="if(event.key==='Enter') kodKaydet()">
                </div>
                <button class="btn btn-bordo" onclick="kodKaydet()">+ Ekle</button>
            </div>
        </div>

        <div style="padding:10px 16px 8px;background:var(--krem2);border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;">
            <span id="liste_baslik" style="font-size:11px;font-weight:800;color:var(--bordo);text-transform:uppercase;letter-spacing:1px;">Özel Kod 1 Listesi</span>
            <span id="liste_sayac" style="font-size:11px;color:var(--text2);font-weight:700;">0 kod</span>
        </div>

        <div style="overflow-y:auto;max-height:calc(100vh - 320px);">
            <table style="width:100%;border-collapse:collapse;">
                <thead><tr>
                    <th class="tablo-th">Kod</th>
                    <th class="tablo-th">Açıklama</th>
                    <th class="tablo-th" style="text-align:center;">Durum</th>
                    <th class="tablo-th" style="text-align:center;">İşlemler</th>
                </tr></thead>
                <tbody id="kodListesi">
                    <tr><td colspan="4" style="padding:20px;text-align:center;color:var(--text2);">Grup seçin...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- DÜZELT MODAL -->
<div class="modal-bg" id="duzenleModal">
    <div class="modal">
        <h3 style="font-size:13px;font-weight:800;color:var(--bordo);margin-bottom:12px;">✏️ Kod Düzelt</h3>
        <input type="hidden" id="duz_id">
        <div class="alan" style="margin-bottom:10px;">
            <label>Kod <span style="font-size:9px;color:var(--text2);text-transform:none;">— değişirse tüm kayıtlar güncellenir</span></label>
            <input type="text" id="duz_kod" maxlength="20" style="text-transform:uppercase;font-weight:700;color:var(--bordo);">
        </div>
        <div class="alan" style="margin-bottom:14px;">
            <label>Açıklama</label>
            <input type="text" id="duz_aciklama" maxlength="155" onkeydown="if(event.key==='Enter') kodGuncelle()">
        </div>
        <div style="display:flex;gap:8px;">
            <button class="btn btn-bordo" style="flex:1;" onclick="kodGuncelle()">✅ Güncelle</button>
            <button class="btn btn-gri" onclick="document.getElementById('duzenleModal').classList.remove('acik')">İptal</button>
        </div>
    </div>
</div>

<script>
const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';

const etiketler = {
    <?php for($i=1;$i<=8;$i++): ?>
    <?= $i ?>: '<?= addslashes($etiketler[$i] ?? 'Özel Kod '.$i) ?>',
    <?php endfor; ?>
};

function etiketlerKaydet() {
    const data = {islem:'etiketler_kaydet', csrf_token:csrf};
    for(let i=1;i<=8;i++) data['etiket_'+i] = document.getElementById('et_'+i).value.trim();
    post(data).then(r=>{r.hata?mesaj(r.hata,false):mesaj(r.basari,true);if(!r.hata)setTimeout(()=>location.reload(),700);});
}

function sinifDegisti() {
    const sinif_no = document.getElementById('k_sinif').value;
    document.getElementById('liste_baslik').textContent = (etiketler[sinif_no]||'Özel Kod '+sinif_no)+' Listesi';
    kodlarYukle();
}

function kodlarYukle() {
    const sinif_no = document.getElementById('k_sinif').value;
    post({islem:'kodlar_getir', sinif_no}).then(kodlar=>{
        const tbody = document.getElementById('kodListesi');
        document.getElementById('liste_sayac').textContent = kodlar.length+' kod';
        if(!kodlar.length){tbody.innerHTML='<tr><td colspan="4" style="padding:20px;text-align:center;color:var(--text2);">Henüz kod eklenmedi.</td></tr>';return;}
        tbody.innerHTML = kodlar.map(k=>`
            <tr>
                <td class="tablo-td" style="font-weight:700;color:var(--bordo);">${k.kod}</td>
                <td class="tablo-td">${k.aciklama}</td>
                <td class="tablo-td" style="text-align:center;">
                    <span class="${k.aktif_mi==1?'badge-a':'badge-p'}">${k.aktif_mi==1?'Aktif':'Pasif'}</span>
                </td>
                <td class="tablo-td" style="text-align:center;white-space:nowrap;display:flex;gap:4px;justify-content:center;">
                    <button class="btn btn-duz" onclick="kodDuzenleAc(${k.id},'${esc(k.kod)}','${esc(k.aciklama)}')">✏️</button>
                    ${k.aktif_mi==1
                        ?`<button class="btn" style="background:#fef3c7;color:#92400e;font-size:11px;padding:3px 8px;" onclick="aktifPasif(${k.id},0)">⏸</button>`
                        :`<button class="btn" style="background:#dcfce7;color:#14532d;font-size:11px;padding:3px 8px;" onclick="aktifPasif(${k.id},1)">▶</button>`
                    }
                    <button class="btn" style="background:#fee2e2;color:#991b1b;font-size:11px;padding:3px 8px;" onclick="silKod(${k.id},'${esc(k.kod)}')">🗑</button>
                </td>
            </tr>`).join('');
    });
}

function esc(s){return String(s||'').replace(/'/g,"\\'").replace(/"/g,'&quot;');}

function kodKaydet() {
    const sinif_no = document.getElementById('k_sinif').value;
    const kod      = document.getElementById('k_kod').value.trim().toUpperCase();
    const aciklama = document.getElementById('k_aciklama').value.trim();
    if(!kod)      {mesaj('Kod giriniz!',false);return;}
    if(!aciklama) {mesaj('Açıklama giriniz!',false);return;}
    post({islem:'kod_kaydet',sinif_no,kod,aciklama}).then(r=>{
        if(r.hata){mesaj(r.hata,false);return;}
        mesaj(kod+' — '+aciklama+' eklendi.',true);
        document.getElementById('k_kod').value='';
        document.getElementById('k_aciklama').value='';
        document.getElementById('k_kod').focus();
        kodlarYukle();
    });
}

function kodDuzenleAc(id,kod,aciklama) {
    document.getElementById('duz_id').value=id;
    document.getElementById('duz_kod').value=kod;
    document.getElementById('duz_aciklama').value=aciklama;
    document.getElementById('duzenleModal').classList.add('acik');
    setTimeout(()=>document.getElementById('duz_kod').focus(),100);
}

function kodGuncelle() {
    const id       = document.getElementById('duz_id').value;
    const yeni_kod = document.getElementById('duz_kod').value.trim().toUpperCase();
    const aciklama = document.getElementById('duz_aciklama').value.trim();
    if(!yeni_kod){mesaj('Kod zorunludur!',false);return;}
    if(!aciklama){mesaj('Açıklama zorunludur!',false);return;}
    post({islem:'kod_guncelle',id,yeni_kod,aciklama}).then(r=>{
        if(r.hata){mesaj(r.hata,false);return;}
        mesaj(r.basari,true);
        document.getElementById('duzenleModal').classList.remove('acik');
        kodlarYukle();
    });
}

function aktifPasif(id,aktif) {
    if(!confirm(aktif?'Aktif yapılsın mı?':'Pasif yapılsın mı?'))return;
    post({islem:'aktif_pasif',id,aktif}).then(r=>{
        r.hata?mesaj(r.hata,false):(mesaj(r.basari,true),kodlarYukle());
    });
}

function silKod(id,kod) {
    if(!confirm('"'+kod+'" silinsin mi?\nKayıtlarda kullanılıyorsa silinemez.'))return;
    post({islem:'sil',id}).then(r=>{
        r.hata?mesaj(r.hata,false):(mesaj(r.basari,true),kodlarYukle());
    });
}

function post(data) {
    if(!data.csrf_token) data.csrf_token=csrf;
    return fetch('',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(data)}).then(r=>r.json());
}

function mesaj(m,ok) {
    const el=document.getElementById('mesaj');
    el.textContent=(ok?'✅ ':'❌ ')+m;
    el.className='mesaj '+(ok?'basari':'hata');
    el.style.display='block';
    setTimeout(()=>el.style.display='none',3000);
}

document.addEventListener('DOMContentLoaded',()=>sinifDegisti());
</script>
</body>
</html>
