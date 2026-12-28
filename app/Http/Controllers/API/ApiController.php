<?php

namespace App\Http\Controllers\API;

use App\Models\Kategori_service;
use Exception;
use Illuminate\Http\Request;
use DateTime;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use App\Helpers\ApiFormatter;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Shift;
use App\Models\Member;
use App\Models\PosisiPetugas;
use App\Models\DesaPetugas;
use App\Models\Kontak;
use App\Models\Blog;
use App\Models\Slider;
use App\Models\Desa;
use App\Models\Pohon;
use App\Models\PengajuanBeku;
use App\Models\Rekening;
use App\Models\Role;
use App\Models\Tobasket;
use App\Models\Noadmin;
use App\Models\Sosmed;
use App\Models\Dataadopsi;
use App\Models\Detailimage;
use App\Models\Pohonimage;
use App\Models\Mitra;
use App\Models\ProgramMitra;
use App\Models\OrganisasiMitra;
use Illuminate\Support\Str;
use App\Models\Testjson;
use App\Models\Confirmasi;
use App\Models\Pesan;
use App\Models\Fototaging;
use App\Models\SpeciesCatalog;
use App\Models\Testimoni;
use App\Models\Partner;
use App\Models\Cerita;
use App\Models\TemplateSertifikat;
use App\Models\TemplateShare;
use App\Models\Tentang;
use App\Models\TentangLangkah;
use App\Models\LaporanKegiatan;
use App\Models\LaporanFoto;
use App\Models\Btor;
use App\Models\BtorOrder;
use App\Models\BtorMemo;
use App\Models\BtorRiwayat;
use App\Models\Pembayarantagging;


use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Mail\SertifikatHadiah;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;


class ApiController extends Controller
{
     protected $messaging;
     
     
      public function __construct()
    {
        // Inisialisasi Firebase Messaging
        $firebase = (new Factory)->withServiceAccount(config('services.firebase.credentials'));
        $this->messaging = $firebase->createMessaging();
    }
    
    
    
    public function saveToken(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'fcm_token' => 'required|string',
        ]);

        $user = User::find($request->user_id);
        $user->fcm_token = $request->fcm_token;
        $user->save();

        return response()->json(['message' => 'Token FCM berhasil disimpan'], 200);
    }

    // Fungsi untuk mendapatkan token FCM user berdasarkan user_id
    public function getToken($user_id)
    {
        $user = User::find($user_id);

        if (!$user || !$user->fcm_token) {
            return response()->json(['message' => 'Token tidak ditemukan'], 404);
        }

        return response()->json(['fcm_token' => $user->fcm_token], 200);
    }
    
    
    
    
    
    
    
    
    
    
    public function sendNotification(Request $request)
    {



    
        $request->validate([
            'token' => 'required',
            'title' => 'required|string',
            'body'  => 'required|string',
        ]);

        $token = $request->token;
        $title = $request->title;
        $body  = $request->body;

        try {
            // Buat pesan notifikasi
            $message = CloudMessage::withTarget('token', $token)
                ->withNotification(Notification::create($title, $body));

            // Kirim notifikasi
            $this->messaging->send($message);

            return response()->json(['success' => true, 'message' => 'Notifikasi berhasil dikirim!']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Gagal mengirim notifikasi', 'error' => $e->getMessage()], 500);
        }

    }

    // Push FCM (HTTP v1 via Kreait) ke member berdasarkan id_token di tabel
    // member. Diam-diam gagal: notifikasi in-app (pesan_notif) tetap tersimpan.
    private function loadPesananTrees($r): array {
        $codes = [];
        if (!empty($r->pohon_pilihan)) {
            $decoded = json_decode((string)$r->pohon_pilihan, true);
            if (is_array($decoded)) {
                foreach ($decoded as $v) {
                    $c = strtoupper(trim((string)$v));
                    if ($c !== '') $codes[$c] = true;
                }
            }
            $codes = array_keys($codes);
        } else {
            $codes = DB::table('mitra_hold_request')
                ->where('idpesanan', $r->id)
                ->where('status', 'approved')
                ->pluck('idpohon')
                ->map(fn($v) => strtoupper((string)$v))
                ->filter()
                ->unique()
                ->values()
                ->all();
        }
        if (count($codes) === 0) return [];
        $adoptersByTree = [];
        foreach (DB::table('data_adopsi')->where('pesanan_id', $r->id)->get(['idpohon','nama']) as $a) {
          $adoptersByTree[strtoupper((string)$a->idpohon)][] = (string)$a->nama;
        }
        foreach ($adoptersByTree as $k => $v) {
          $adoptersByTree[$k] = array_values(array_unique($v));
        }
        $trows = Pohon::whereIn('idpohon', $codes)
            ->select('idpohon', 'localname', 'species', 'desa', 'diameter', 'tinggi', 'foto_pohon')
            ->get();
        $map = [];
        foreach ($trows as $t) $map[strtoupper((string)$t->idpohon)] = $t;
        $trees = [];
        foreach ($codes as $c) {
            $t = $map[$c] ?? null;
            $trees[] = [
                'code' => $c,
                'localName' => $t ? (string)$t->localname : $c,
                'species' => $t && $t->species ? (string)$t->species : null,
                'desa' => $t ? (string)$t->desa : null,
                'diameterCm' => $t && $t->diameter !== null ? (float)$t->diameter : null,
                'heightM' => $t && $t->tinggi !== null ? (float)$t->tinggi : null,
                'photoUrl' => $t && $t->foto_pohon ? (string)$t->foto_pohon : null,
                'adopters' => $adoptersByTree[$c] ?? [],
            ];
        }
        return $trees;
    }

    private function kirimPush($idmember, $title, $body){        try {
            $m = Member::find($idmember);
            if (!$m || !$m->id_token) { return; }
            $message = CloudMessage::withTarget('token', $m->id_token)
                ->withNotification(Notification::create($title, $body))
                ->withData(['title' => $title, 'body' => $body]);
            $this->messaging->send($message);
        } catch (\Exception $e) {
            Log::info('kirimPush gagal idmember='.$idmember.' : '.$e->getMessage());
        }
    }

    // Pesan + push ke semua admin saat member check out order. Dulu tugas
    // endpoint sendNotif, tapi app tak pernah memanggilnya — kini melekat
    // di alur confirmasipembayaran supaya notifikasi pasti terkirim.
    private function notifikasiCheckoutAdmin($idmember, $idconfirmation = null){
        $m = Member::find($idmember);
        $namauser = $m ? $m->name : '';
        foreach (Member::where('admin',1)->get() as $k) {
            $isip = "Hallo Admin Pohon Asuh ada Order Check Out pohon dari Nama: {$namauser} ";
            $isipen = "Hello Pohon Asuh Admin, there is a tree Check Out order from Name: {$namauser} ";
            $pesan = new Pesan();
            $pesan->idmember = $k->id;
            $pesan->pesan = $isip;
            $pesan->pesan_en = $isipen;
            // Halaman /admin/verifikasi/[code] mencocokkan ID confirmation
            // (angka), bukan nomor invoice "#Ymd<n>".
            $pesan->link = $idconfirmation
                ? '/admin/verifikasi/' . (int) $idconfirmation
                : '/admin/verifikasi';
            $pesan->status = "noread";
            $pesan->save();
            $this->kirimPush($k->id, 'CheckOut Trees', $isip);
        }
    }

    // ===== Email transaksional via Resend (verifikasi email & reset password) =====

    // Kirim email HTML via Resend API. Fail-soft: kegagalan pihak ketiga tidak
    // menggagalkan alur utama — dicatat di log, ada jalur kirim ulang.
    // $lampiran: [['filename' => 'x.pdf', 'content' => base64], ...] (opsional).
    private function kirimEmailResend($to, $subjek, $html, $replyTo = null, $lampiran = [], $cc = []){
        if (!env('RESEND_KEY')) {
            Log::warning('RESEND_KEY belum diisi — email tidak dikirim ke '.$to);
            return false;
        }
        try {
            $payload = [
                'from' => env('MAIL_FROM', 'Pohon Asuh <noreply@pohonasuh.io>'),
                'to' => [$to],
                'subject' => $subjek,
                'html' => $html,
            ];
            if ($replyTo) $payload['reply_to'] = $replyTo;
            if (!empty($lampiran)) $payload['attachments'] = $lampiran;
            if (!empty($cc)) $payload['cc'] = array_values($cc);
            $r = Http::withToken(env('RESEND_KEY'))
                ->timeout(empty($lampiran) ? 15 : 40)
                ->post('https://api.resend.com/emails', $payload);
            if ($r->failed()) {
                Log::error('Resend gagal ke '.$to.' : '.$r->status().' '.$r->body());
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            Log::error('Resend exception: '.$e->getMessage());
            return false;
        }
    }

    // Kerangka email HTML seragam (header emerald, tombol, catatan, footer).
    private function templateEmail($judul, $isi, $tombolLabel, $link, $catatan){
        $linkEsc = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');
        return '<!doctype html><html><body style="margin:0;padding:0;background:#f4f6f5;font-family:Segoe UI,Roboto,Helvetica,Arial,sans-serif;">'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:32px 12px;">'
            .'<table role="presentation" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:12px;overflow:hidden;">'
            .'<tr><td style="background:#059669;padding:14px 28px;"><img src="https://pohonasuh.io/images/logo_email_header.png" alt="Pohon Asuh" width="200" height="56" style="display:inline-block;vertical-align:middle;"></td></tr>'
            .'<tr><td style="padding:28px;">'
            .'<h2 style="margin:0 0 12px;font-size:18px;color:#064e3b;">'.$judul.'</h2>'
            .'<p style="margin:0 0 16px;font-size:14px;line-height:22px;color:#374151;">'.$isi.'</p>'
            .'<p style="margin:0 0 24px;text-align:center;"><a href="'.$linkEsc.'" style="background:#059669;color:#ffffff;padding:12px 28px;border-radius:8px;text-decoration:none;font-size:14px;font-weight:600;display:inline-block;">'.$tombolLabel.'</a></p>'
            .'<p style="margin:0 0 8px;font-size:12px;line-height:18px;color:#6b7280;">Jika tombol tidak berfungsi, salin tautan berikut ke browser:<br>'.$linkEsc.'</p>'
            .'<p style="margin:0;font-size:12px;color:#6b7280;">'.$catatan.'</p>'
            .'</td></tr>'
            .'<tr><td style="padding:16px 28px;background:#f9fafb;font-size:11px;color:#9ca3af;">Email otomatis — mohon jangan dibalas. Pohon Asuh &middot; pohonasuh.io</td></tr>'
            .'</table></td></tr></table></body></html>';
    }

    // Buat token baru untuk email+jenis — token lama dihapus supaya selalu
    // yang terbaru yang berlaku. DB hanya menyimpan hash sha256; token plain
    // hanya ada di link email (di environment local token dicatat ke log
    // untuk memudahkan pengujian).
    private function buatTokenEmail($email, $jenis){
        DB::table('email_tokens')->where(['email' => $email, 'jenis' => $jenis])->delete();
        $plain = bin2hex(random_bytes(32));
        DB::table('email_tokens')->insert([
            'email' => $email,
            'jenis' => $jenis,
            'token_hash' => hash('sha256', $plain),
            'created_at' => now(),
        ]);
        if (app()->environment('local')) {
            Log::info("token {$jenis} untuk {$email}: {$plain}");
        }
        return $plain;
    }

    // Template email OTP — kode besar di tengah, tanpa tombol/tautan.
    private function templateEmailOtp($judul, $isi, $kode, $catatan){
        return '<!doctype html><html><body style="margin:0;padding:0;background:#f4f6f5;font-family:Segoe UI,Roboto,Helvetica,Arial,sans-serif;">'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:32px 12px;">'
            .'<table role="presentation" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:12px;overflow:hidden;">'
            .'<tr><td style="background:#059669;padding:14px 28px;"><img src="https://pohonasuh.io/images/logo_email_header.png" alt="Pohon Asuh" width="200" height="56" style="display:inline-block;vertical-align:middle;"></td></tr>'
            .'<tr><td style="padding:28px;">'
            .'<h2 style="margin:0 0 12px;font-size:18px;color:#064e3b;">'.$judul.'</h2>'
            .'<p style="margin:0 0 20px;font-size:14px;line-height:22px;color:#374151;">'.$isi.'</p>'
            .'<p style="margin:0 0 24px;text-align:center;"><span style="display:inline-block;letter-spacing:10px;font-size:32px;font-weight:700;color:#064e3b;background:#ecfdf5;border:1px solid #a7f3d0;border-radius:10px;padding:14px 20px 14px 30px;">'.htmlspecialchars($kode, ENT_QUOTES, 'UTF-8').'</span></p>'
            .'<p style="margin:0;font-size:12px;line-height:18px;color:#6b7280;">'.$catatan.'</p>'
            .'</td></tr>'
            .'<tr><td style="padding:16px 28px;background:#f9fafb;font-size:11px;color:#9ca3af;">Email otomatis — mohon jangan dibalas. Pohon Asuh &middot; pohonasuh.io</td></tr>'
            .'</table></td></tr></table></body></html>';
    }

    // Buat OTP reset 6 digit. Berbeda dari token panjang, kode OTP hanya
    // punya 1 juta kombinasi — hash sha256 polos bisa di-brute force offline,
    // maka kode di-salt APP_KEY sebelum dihash; percobaan salah dibatasi 5x
    // (kolom attempts) dan masa berlaku hanya 10 menit.
    private function buatOtpReset($email, $jenis = 'reset'){
        DB::table('email_tokens')->where(['email' => $email, 'jenis' => $jenis])->delete();
        $kode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        DB::table('email_tokens')->insert([
            'email' => $email,
            'jenis' => $jenis,
            'token_hash' => hash('sha256', $email . '|' . $jenis . '|' . $kode . '|' . env('APP_KEY')),
            'attempts' => 0,
            'created_at' => now(),
        ]);
        if (app()->environment('local')) {
            Log::info("otp {$jenis} untuk {$email}: {$kode}");
        }
        return $kode;
    }

    // Invoice order versi acak (10 karakter alfanumerik tanpa karakter ambigu,
    // pola sama dengan order dari app) — tidak berurutan sehingga nomor order
    // tidak membocorkan volume transaksi. Kolom invoice varchar(15): "#" + 10.
    private function buatInvoiceAcak(){
        $charset = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        do {
            $invoice = '#' . substr(str_shuffle(str_repeat($charset, 10)), 0, 10);
        } while (Confirmasi::where('invoice', $invoice)->exists());
        return $invoice;
    }

    private function kirimEmailVerifikasiKe($m){
        $token = $this->buatTokenEmail($m->emaile, 'verify');
        $link = rtrim(env('WEB_URL', 'https://pohonasuh.io'), '/') . '/verifikasi?token=' . $token;
        return $this->kirimEmailResend(
            $m->emaile,
            'Verifikasi Email — Pohon Asuh',
            $this->templateEmail(
                'Verifikasi Email Anda',
                'Halo '.htmlspecialchars($m->name, ENT_QUOTES, 'UTF-8').', terima kasih telah mendaftar di Pohon Asuh. Klik tombol berikut untuk mengaktifkan akun Anda:',
                'Verifikasi Email',
                $link,
                'Tautan berlaku 24 jam dan hanya bisa dipakai sekali. Jika Anda tidak merasa mendaftar, abaikan email ini.'
            )
        );
    }

    // Registrasi / refresh token FCM device dari app tanpa login ulang.
    public function updatedevicetoken(Request $request){
        $id = $request->input('id');
        $token = $request->input('id_token');
        if ($id === null || $token === null || $token === '') {
            return response()->json(['value' => '400', 'pesan' => 'id dan id_token wajib diisi'], 400);
        }
        $m = Member::find($id);
        if (!$m) {
            return response()->json(['value' => '404', 'pesan' => 'member tidak ditemukan'], 404);
        }
        $m->id_token = $token;
        $m->update();
        return response()->json(['value' => '200', 'pesan' => 'Token diperbarui']);
    }
    
    
    
    
    
    
    
    
    public function lihatfototaging(Request $request){
      $data=Fototaging::where('idpohon',$request->idpohon)->get();
      if(count($data)>0){
    $items = array();
    foreach ($data as $k) {
      $b['urlGambar'] = $k->urlGambar;

      array_push($items, $b);
    }
    return response()->json($items);
  }else {
    $items = array();
    array_push($items);
    return response()->json($items);
  }
  }

    // Progres tagging satu order (web, sisi donatur): semua pohon dalam
    // invoice + status proses + bukti foto. Foto di-scope per idadopsi —
    // riwayat foto pohon dari siklus adopsi LAMA (idadopsi 0/NULL) tidak
    // ikut, berbeda dgn lihatfototaging yang query per idpohon.
    public function fototagingorder(Request $request){
      $invoice = $request->input('invoice');
      if (!$invoice) {
        return response()->json([
            'value' => '400',
            'pesan' => 'invoice wajib diisi',
        ], 400);
      }
      // idpohon tak unik di data_pohon → dedup MIN(id) agar join 1:1 (anti fan-out)
      $rows = Dataadopsi::join(
              DB::raw('(SELECT idpohon, MIN(id) AS pmin_id FROM data_pohon GROUP BY idpohon) pmin'),
              'data_adopsi.idpohon', '=', 'pmin.idpohon')
          ->join('data_pohon', 'data_pohon.id', '=', 'pmin.pmin_id')
          ->where('data_adopsi.invoice', $invoice)
          ->orderBy('data_adopsi.id')
          ->get(['data_adopsi.id', 'data_adopsi.idpohon', 'data_adopsi.proses',
              'data_pohon.localname', 'data_pohon.desa']);

      $items = array();
      $labelDesa = Desa::pluck('label', 'nama'); // label tampilan (bukan slug)
      foreach ($rows as $k) {
          $b['idadopsi'] = $k->id;
          $b['idpohon'] = $k->idpohon;
          $b['proses'] = (int) $k->proses;
          $b['localname'] = $k->localname;
          $b['desa'] = $k->desa;
          $b['desa_label'] = $labelDesa->get($k->desa) ?: $k->desa;
          $b['foto'] = Fototaging::where('idadopsi', $k->id)
              ->orderBy('id')
              ->get(['id', 'urlGambar', 'tanggal'])
              ->map(function ($f) {
                  return [
                      'id' => $f->id,
                      'url' => $f->urlGambar,
                      // kolom DATE kembali sebagai string Y-m-d (model tak
                      // memakai cast $dates)
                      'tanggal' => $f->tanggal !== null ? (string) $f->tanggal : null,
                  ];
              })
              ->values()
              ->all();
          array_push($items, $b);
      }
      return response()->json($items);
    }
    
    
    
    
public function addfototaging(Request $request){
    if($r = $this->guardAccTagging($request->input('idadopsi'))) return $r;

    $data=new Fototaging();

    $data->idpohon=$request->input("idpohon");
    $data->tanggal=$request->input("tanggal");
    $data->idmember=$request->input("idmember");
    $data->idadopsi=$request->input("idadopsi");
    $data->urlGambar=$request->input("urlGambar");
    $data->save();

     return response()->json([
                'value'=>'200',
                'pesan' =>"Success",
        ]);

}

// Upload foto taging langsung (multipart): file disimpan di server,
// row foto_tagging diisi URL self-hosted (tanpa Supabase).
public function uploadfototaging(Request $request){
    if (!$request->hasFile('image')) {
        return response()->json([
            'value'=>'400',
            'pesan'=>'No file uploaded',
        ], 400);
    }
    if($r = $this->guardAccTagging($request->input('idadopsi'))) return $r;

    $file=$request->file('image');
    $name_file='taging_'.time().'_'.strtoupper(substr(md5(uniqid(rand(), true)), 0, 6)).'.'.$file->getClientOriginalExtension();
    $destinationPath=base_path('public/upload/taging');
    if (!file_exists($destinationPath)) {
        mkdir($destinationPath, 0775, true);
    }
    $file->move($destinationPath, $name_file);

    $url=$request->getSchemeAndHttpHost().str_replace('/index.php', '', $request->getBaseUrl()).'/upload/taging/'.$name_file;

    $data=new Fototaging();
    $data->idpohon=$request->input('idpohon');
    $data->tanggal=$request->input('tanggal');
    $data->idmember=$request->input('idmember');
    $data->idadopsi=$request->input('idadopsi');
    $data->urlGambar=$url;
    $data->save();

    return response()->json([
        'value'=>'200',
        'pesan'=>'Success',
        'url'=>$url,
    ]);
}

// Hapus satu foto tagging: row + file fisik di public/upload/taging.
// Hanya diizinkan selama order masih dalam proses tagging (proses=2,
// acc_tagging=1) — foto order yang sudah selesai terkunci sebagai bukti
// tagging (guard sama dengan upload).
public function hapusfototaging(Request $request){
    $foto = Fototaging::find($request->input('id'));
    if (!$foto) {
        return response()->json([
            'value'=>'404',
            'pesan'=>'Foto tidak ditemukan',
        ], 404);
    }
    if($r = $this->guardAccTagging($foto->idadopsi)) return $r;

    // Hanya file self-hosted milik endpoint upload (prefix taging_) yang
    // dihapus dari disk; URL eksternal (Supabase lama) cukup hapus row.
    $nama = basename((string) parse_url((string) $foto->urlGambar, PHP_URL_PATH));
    if ($nama && str_starts_with($nama, 'taging_')) {
        $path = base_path('public/upload/taging').'/'.$nama;
        if (file_exists($path)) @unlink($path);
    }
    $foto->delete();

    return response()->json([
        'value'=>'200',
        'pesan'=>'Foto dihapus',
    ]);
}

// Kontak dinamos Contact Us: satu baris (id=1), di-set admin dari app.
// (Media sosial pindah ke tabel sosmed — CRUD getsosmed dkk.)
public function getkontak(){
    $k = Kontak::find(1);
    return response()->json([
        'nama' => $k->nama ?? '',
        'telepon' => $k->telepon ?? '',
        'whatsapp' => $k->whatsapp ?? '',
        'email' => $k->email ?? '',
    ]);
}

public function updatekontak(Request $request){
    Kontak::updateOrCreate(
        ['id' => 1],
        [
            'nama' => $request->input('nama') ?? '',
            'telepon' => $request->input('telepon') ?? '',
            'whatsapp' => $request->input('whatsapp') ?? '',
            'email' => $request->input('email') ?? '',
        ]
    );
    return response()->json([
        'value' => '200',
        'pesan' => 'Kontak diperbarui',
    ]);
}

// Pelacakan posisi petugas taging: upsert per idmember.
public function updateposisi(Request $request){
    $idmember=$request->input('idmember');
    $lat=$request->input('lat');
    $lng=$request->input('lng');
    if ($idmember===null || $lat===null || $lng===null) {
        return response()->json([
            'value'=>'400',
            'pesan'=>'idmember, lat, lng wajib diisi',
        ], 400);
    }

    $posisi = PosisiPetugas::updateOrCreate(
        ['idmember'=>$idmember],
        ['lat'=>$lat, 'lng'=>$lng]
    );
    // Koordinat sama (GPS stabil) → tak ada atribut dirty → Eloquent
    // melompati UPDATE dan updated_at tak berubah. touch() memaksa
    // refresh timestamp agar admin tahu petugas masih aktif mengirim.
    $posisi->touch();

    return response()->json([
        'value'=>'200',
        'pesan'=>'Success',
    ]);
}

// Data penugasan petugas per desa + daftar petugas (halaman admin).
// Satu desa boleh banyak petugas (pivot desa_petugas), satu petugas boleh banyak desa.
public function penugasandesa(){
    $desaRows = Desa::orderBy('nama')->get(['id','nama','provinsi','foto']);
    $petugasRows = Member::where('admin',2)->orderBy('name')->get(['id','name','emaile']);

    $petugasById = array();
    foreach ($petugasRows as $p) {
        $petugasById[$p->id] = $p;
    }

    $perDesa = array();
    $perPetugas = array();
    foreach (DesaPetugas::all() as $pv) {
        $perDesa[$pv->iddesa][] = $pv->idpetugas;
        $perPetugas[$pv->idpetugas][] = $pv->iddesa;
    }
    $namaDesaById = array();
    foreach ($desaRows as $d) {
        $namaDesaById[$d->id] = $d->nama;
    }

    $desa = array();
    foreach ($desaRows as $d) {
        $b['iddesa'] = $d->id;
        $b['nama'] = $d->nama;
        $b['provinsi'] = $d->provinsi;
        $b['foto'] = $d->foto;
        $list = array();
        if (isset($perDesa[$d->id])) {
            foreach ($perDesa[$d->id] as $pid) {
                $p = isset($petugasById[$pid]) ? $petugasById[$pid] : null;
                if ($p) {
                    array_push($list, [
                        'idpetugas' => $p->id,
                        'nama' => $p->name,
                        'email' => $p->emaile,
                    ]);
                }
            }
        }
        $b['petugas'] = $list;
        $b['jmlpetugas'] = count($list);
        array_push($desa, $b);
    }

    $petugas = array();
    foreach ($petugasRows as $p) {
        $milik = isset($perPetugas[$p->id]) ? $perPetugas[$p->id] : array();
        $namaMilik = array();
        foreach ($milik as $iddesa) {
            if (isset($namaDesaById[$iddesa])) {
                array_push($namaMilik, $namaDesaById[$iddesa]);
            }
        }
        $b2['idmember'] = $p->id;
        $b2['nama'] = $p->name;
        $b2['email'] = $p->emaile;
        $b2['jumdesa'] = count($namaMilik);
        $b2['desa_list'] = implode(', ', $namaMilik);
        array_push($petugas, $b2);
    }

    return response()->json(['desa'=>$desa, 'petugas'=>$petugas]);
}

// Sinkron daftar petugas satu desa (idpetugas = 'id1,id2,...' atau '' utk lepas semua).
public function updatedesapetugas(Request $request){
    $iddesa=$request->input('iddesa');
    $idpetugasRaw=$request->input('idpetugas');
    if ($iddesa===null) {
        return response()->json([
            'value'=>'400',
            'pesan'=>'iddesa wajib diisi',
        ], 400);
    }
    $desa=Desa::find($iddesa);
    if (!$desa) {
        return response()->json([
            'value'=>'404',
            'pesan'=>'Desa tidak ditemukan',
        ], 404);
    }

    $ids=array();
    foreach (explode(',', (string)$idpetugasRaw) as $v) {
        $v=trim($v);
        if ($v!=='') {
            array_push($ids, $v);
        }
    }
    $ids=array_values(array_unique($ids));
    foreach ($ids as $id) {
        $member=Member::where([['id',$id],['admin',2]])->first();
        if (!$member) {
            return response()->json([
                'value'=>'404',
                'pesan'=>'Petugas tidak ditemukan',
            ], 404);
        }
    }

    DesaPetugas::where('iddesa',$iddesa)->delete();
    foreach ($ids as $id) {
        DesaPetugas::create(['iddesa'=>$iddesa, 'idpetugas'=>$id]);
    }

    return response()->json([
        'value'=>'200',
        'pesan'=>'Success',
    ]);
}

// Daftar posisi terakhir semua petugas (member admin=2).
public function posisipetugas(){
    $rows=PosisiPetugas::join('member', 'member.id', '=', 'posisi_petugas.idmember')
        ->where('member.admin', 2)
        ->get(['posisi_petugas.idmember', 'member.name as nama', 'member.emaile as email', 'posisi_petugas.lat', 'posisi_petugas.lng', 'posisi_petugas.updated_at']);

    $items=array();
    foreach ($rows as $r) {
        $b['idmember']=$r->idmember;
        $b['nama']=$r->nama;
        $b['email']=$r->email;
        $b['lat']=$r->lat;
        $b['lng']=$r->lng;
        $b['updated_at']=$r->updated_at;
        array_push($items, $b);
    }
    return response()->json($items);
}

// Seluruh pohon satu desa (semua status) — data minimum utk peta offline tagging.
public function pohonmapdesa(Request $request){
    $this->bukaBekuKedaluwarsa();
    $desa=$request->input('desa');

    $data=Pohon::where('desa', $desa)
        ->orderBy('idpohon')
        ->get(['id', 'idpohon', 'localname', 'species', 'latitude', 'longitude', 'adopted']);

    return response()->json($data);
}

// Daftar seluruh member utk kelola user di web admin.
public function getmembers(){
    $members=Member::orderByDesc('id')
        ->get(['id', 'name', 'emaile', 'hp', 'admin', 'idrole', 'aktif', 'tanggal', 'address']);

    return response()->json($members);
}

// ===== Kelola Role & Izin (web admin) =====
// Izin yang dikenal backend — selaras dengan IZIN di web (src/lib/hak.ts).
private function izinValid(): array {
    return ['memo', 'mitra'];
}

// Izin member segar dari role di DB — dipakai endpoint memo agar pencabutan
// role langsung berlaku tanpa menunggu session web diperbarui. Level admin
// TIDAK dianggap otomatis ber-izin: memo murni berbasis role.
private function izinMember(int $idMember): array {
    $m = Member::find($idMember);
    if (!$m || !$m->idrole) return [];
    $r = Role::find($m->idrole);
    return $r && is_array($r->izin) ? $r->izin : [];
}

public function rolelist(){
    $roles=Role::orderBy('nama')->get();
    $jumlah=Member::whereNotNull('idrole')
        ->selectRaw('idrole, COUNT(*) n')
        ->groupBy('idrole')
        ->pluck('n', 'idrole');

    return response()->json($roles->map(function ($r) use ($jumlah) {
        return [
            'id'=>$r->id,
            'nama'=>$r->nama,
            'izin'=>$r->izin ?? [],
            'jumlah'=>(int)($jumlah[$r->id] ?? 0),
        ];
    })->values());
}

public function tambahrole(Request $request){
    $nama=trim((string)$request->input('nama'));
    $izin=(array)$request->input('izin', []);
    if ($nama === '') {
        return response()->json(['value'=>'400','pesan'=>'Nama role wajib diisi'], 400);
    }
    if (Role::where('nama', $nama)->exists()) {
        return response()->json(['value'=>'409','pesan'=>'Nama role sudah dipakai'], 409);
    }
    Role::create([
        'nama'=>$nama,
        'izin'=>array_values(array_intersect($this->izinValid(), $izin)),
    ]);
    return response()->json(['value'=>'200','pesan'=>'Role ditambahkan']);
}

public function editrole(Request $request){
    $id=(int)$request->input('id');
    $nama=trim((string)$request->input('nama'));
    $izin=(array)$request->input('izin', []);
    $role=Role::find($id);
    if (!$role) {
        return response()->json(['value'=>'404','pesan'=>'Role tidak ditemukan'], 404);
    }
    if ($nama === '') {
        return response()->json(['value'=>'400','pesan'=>'Nama role wajib diisi'], 400);
    }
    if (Role::where('nama', $nama)->where('id', '!=', $id)->exists()) {
        return response()->json(['value'=>'409','pesan'=>'Nama role sudah dipakai'], 409);
    }
    $role->nama=$nama;
    $role->izin=array_values(array_intersect($this->izinValid(), $izin));
    $role->save();
    return response()->json(['value'=>'200','pesan'=>'Role diperbarui']);
}

public function hapusrole(Request $request){
    $id=(int)$request->input('id');
    $role=Role::find($id);
    if (!$role) {
        return response()->json(['value'=>'404','pesan'=>'Role tidak ditemukan'], 404);
    }
    Member::where('idrole', $id)->update(['idrole'=>null]);
    $role->delete();
    return response()->json(['value'=>'200','pesan'=>'Role dihapus']);
}

public function setmemberrole(Request $request){
    $idmember=(int)$request->input('idmember');
    $idrole=$request->input('idrole'); // '' / null = lepas role
    $member=Member::find($idmember);
    if (!$member) {
        return response()->json(['value'=>'404','pesan'=>'Member tidak ditemukan'], 404);
    }
    if ($idrole === null || $idrole === '') {
        $member->idrole=null;
    } else {
        $idrole=(int)$idrole;
        if (!Role::find($idrole)) {
            return response()->json(['value'=>'404','pesan'=>'Role tidak ditemukan'], 404);
        }
        $member->idrole=$idrole;
    }
    $member->save();
    return response()->json(['value'=>'200','pesan'=>'Role member diperbarui']);
}

// Buat akun member dari web admin (Kelola User) — utamanya akun petugas.
// Password memakai skema login lama md5(sha1()) agar bisa dipakai login
// web & aplikasi mobile.
public function tambahmember(Request $request){
    $name = trim((string)$request->input('name'));
    $emaile = trim((string)$request->input('emaile'));
    $hp = trim((string)$request->input('hp'));
    $passe = (string)$request->input('passe');
    $admin = $request->input('admin', 2);
    $admin = ($admin === '' || $admin === null) ? 2 : (int)$admin;

    if ($name === '' || $emaile === '' || $passe === '') {
        return response()->json(['value'=>'400','pesan'=>'Nama, email, dan password wajib diisi'], 400);
    }
    if (!filter_var($emaile, FILTER_VALIDATE_EMAIL)) {
        return response()->json(['value'=>'400','pesan'=>'Format email tidak valid'], 400);
    }
    if (strlen($passe) < 6) {
        return response()->json(['value'=>'400','pesan'=>'Password minimal 6 karakter'], 400);
    }
    if (!in_array($admin, [0, 1, 2], true)) {
        return response()->json(['value'=>'400','pesan'=>'Peran tidak valid'], 400);
    }
    if (Member::where('emaile', $emaile)->exists()) {
        return response()->json(['value'=>'409','pesan'=>'Email sudah terdaftar'], 409);
    }

    $m = new Member();
    $m->tanggal = date('Y-m-d');
    $m->name = $name;
    $m->emaile = $emaile;
    $m->hp = $hp;
    $m->passe = md5(sha1($passe));
    $m->count = 0;
    $m->admin = $admin;
    $m->confirmed = 'yes';
    $m->tampil = 'yes';
    $m->status = 'Member';
    $m->mati = 0;
    $m->coba = 0;
    $m->kode = '';
    $m->foto = '';
    $m->tentang = '';
    $m->job = '';
    $m->id_token = '';
    $m->save();

    return response()->json(['value'=>'200','pesan'=>'Akun dibuat','id'=>$m->id]);
}

// Ubah peran member (0 donatur, 1 admin, 2 petugas) dari web admin.
public function setmemberadmin(Request $request){
    $idmember = (int)$request->input('idmember');
    $idadmin = (int)$request->input('idadmin');
    $admin = (int)$request->input('admin');

    if (!in_array($admin, [0, 1, 2], true)) {
        return response()->json(['value'=>'400','pesan'=>'Peran tidak valid'], 400);
    }
    if ($idmember === $idadmin) {
        return response()->json(['value'=>'400','pesan'=>'Tidak dapat mengubah peran akun sendiri'], 400);
    }
    $member = Member::find($idmember);
    if (!$member) {
        return response()->json(['value'=>'404','pesan'=>'Member tidak ditemukan'], 404);
    }
    $member->admin = $admin;
    $member->save();
    return response()->json(['value'=>'200','pesan'=>'Peran member diperbarui']);
}

// Aktifkan / nonaktifkan member (login ditolak bila aktif=0).
public function updatestatusmember(Request $request){
    $idmember=$request->input('idmember');
    $idadmin=$request->input('idadmin');
    $aktif=$request->input('aktif');

    if ($idmember===null || $aktif===null) {
        return response()->json([
            'value'=>'400',
            'pesan'=>'idmember dan aktif wajib diisi',
        ], 400);
    }
    if ((string)$idmember === (string)$idadmin) {
        return response()->json([
            'value'=>'400',
            'pesan'=>'Tidak dapat mengubah status akun sendiri',
        ], 400);
    }
    if (!in_array((string)$aktif, ['0', '1'], true)) {
        return response()->json([
            'value'=>'400',
            'pesan'=>'aktif hanya boleh 0 atau 1',
        ], 400);
    }

    $member=Member::find($idmember);
    if (!$member) {
        return response()->json([
            'value'=>'404',
            'pesan'=>'Member tidak ditemukan',
        ], 404);
    }

    $member->aktif=(int)$aktif;
    $member->update();

    return response()->json([
        'value'=>'200',
        'pesan'=>'Success',
    ]);
}

// ===== Kelola profil member (web + mobile) =====

// Ubah data diri member sendiri (nama, hp, pekerjaan, alamat).
// hp wajib unik karena loginuser mencari member via `orwhere hp` —
// duplikat membuat login ambigu. Response selalu 200 + value code agar
// pesan error tetap terbaca client (pola loginuser).
public function updateprofil(Request $request){
    $id=$request->input('id');
    $name=trim((string)$request->input('name'));
    $hp=trim((string)$request->input('hp'));

    if($id===null || $name==='' || $hp===''){
        return response()->json([
            'value'=>'400',
            'pesan'=>'Nama dan nomor HP wajib diisi',
        ]);
    }

    $m=Member::find($id);
    if(!$m){
        return response()->json([
            'value'=>'404',
            'pesan'=>'Member tidak ditemukan',
        ]);
    }

    $hpLain=Member::where('hp',$hp)->where('id','!=',$id)->first();
    if($hpLain){
        return response()->json([
            'value'=>'409',
            'pesan'=>'Nomor HP sudah dipakai akun lain',
        ]);
    }

    $m->name=$name;
    $m->hp=$hp;
    if($request->filled('job')) $m->job=trim((string)$request->input('job'));
    if($request->filled('address')) $m->address=trim((string)$request->input('address'));
    $m->update();

    return response()->json([
        'value'=>'200',
        'pesan'=>'Success',
    ]);
}

// Ganti password member sendiri. Hash sama dengan register: md5(sha1(raw)).
public function gantipassword(Request $request){
    $id=$request->input('id');
    $lama=(string)$request->input('passe_lama');
    $baru=(string)$request->input('passe_baru');

    if($id===null || $lama==='' || $baru===''){
        return response()->json([
            'value'=>'400',
            'pesan'=>'Password lama dan baru wajib diisi',
        ]);
    }
    if(strlen($baru)<6){
        return response()->json([
            'value'=>'400',
            'pesan'=>'Password baru minimal 6 karakter',
        ]);
    }

    $m=Member::find($id);
    if(!$m){
        return response()->json([
            'value'=>'404',
            'pesan'=>'Member tidak ditemukan',
        ]);
    }

    if(md5(sha1($lama)) !== $m->passe){
        return response()->json([
            'value'=>'401',
            'pesan'=>'Password lama tidak sesuai',
        ]);
    }

    $m->passe=md5(sha1($baru));
    $m->update();

    return response()->json([
        'value'=>'200',
        'pesan'=>'Success',
    ]);
}

// Upload foto profil member (multipart param "foto", jpg/jpeg/png/webp ≤2MB —
// pola prosesFotoPohon). File lama milik user sama dihapus agar tidak yatim.
public function uploadfotoprofil(Request $request){
    $id=$request->input('id');
    $m=$id!==null?Member::find($id):null;
    if(!$m){
        return response()->json([
            'value'=>'404',
            'pesan'=>'Member tidak ditemukan',
        ]);
    }

    if(!$request->hasFile('foto')){
        return response()->json([
            'value'=>'400',
            'pesan'=>'File foto wajib dilampirkan',
        ]);
    }
    $file=$request->file('foto');
    $ext=strtolower($file->getClientOriginalExtension());
    if(!in_array($ext,['jpg','jpeg','png','webp'])){
        return response()->json([
            'value'=>'400',
            'pesan'=>'Ekstensi foto harus jpg/jpeg/png/webp',
        ]);
    }
    if($file->getSize()>2*1024*1024){
        return response()->json([
            'value'=>'400',
            'pesan'=>'Ukuran foto maksimal 2MB',
        ]);
    }

    $name_file='profil_'.$id.'_'.time().'_'.strtoupper(substr(md5(uniqid(rand(), true)),0,4)).'.'.$ext;
    $destinationPath=base_path('public/upload/profil');
    if(!file_exists($destinationPath)){
        mkdir($destinationPath,0775,true);
    }
    $file->move($destinationPath,$name_file);
    $url=$request->getSchemeAndHttpHost().str_replace('/index.php','',$request->getBaseUrl()).'/upload/profil/'.$name_file;

    // Hapus foto lama bila file upload profil milik user ini (jangan sentuh
    // URL eksternal).
    $lamaFile=(string)$m->foto;
    if($lamaFile!=='' && str_contains($lamaFile,'/upload/profil/profil_'.$id.'_')){
        $basename=basename(parse_url($lamaFile,PHP_URL_PATH) ?: '');
        if($basename!=='' && file_exists($destinationPath.'/'.$basename)){
            @unlink($destinationPath.'/'.$basename);
        }
    }

    $m->foto=$url;
    $m->update();

    return response()->json([
        'value'=>'200',
        'pesan'=>'Success',
        'foto'=>$url,
    ]);
}

// Seluruh sertifikat (data_adopsi ber-certnum) utk kelola sertifikat web admin.
// idpohon di data_pohon tidak unik (ada duplikat) → GROUP BY data_adopsi.id
// agar satu sertifikat tak muncul dua kali; leftJoin utk pohon yg sudah dihapus.
public function allcertificate(){
    $rows=Dataadopsi::join('member', 'member.id', '=', 'data_adopsi.pengasuh')
        ->leftJoin('data_pohon', 'data_pohon.idpohon', '=', 'data_adopsi.idpohon')
        ->whereNotNull('data_adopsi.certnum')
        ->where('data_adopsi.certnum', '!=', '')
        ->groupBy('data_adopsi.id')
        ->orderByDesc('data_adopsi.id')
        ->selectRaw('data_adopsi.id, data_adopsi.certnum, member.name as nama, data_adopsi.idpohon, MIN(data_pohon.localname) as localname, data_adopsi.invoice, data_adopsi.tgl_adopt, data_adopsi.tgl_exp, data_adopsi.proses, MIN(data_pohon.desa) as desa')
        ->get()
        ->map(function ($r) {
            return [
                'id' => $r->id,
                'certnum' => $r->certnum,
                'nama' => $r->nama,
                'idpohon' => $r->idpohon,
                'localname' => $r->localname ?? '-',
                'invoice' => $r->invoice,
                'tgl_adopt' => $r->tgl_adopt,
                'tgl_exp' => $r->tgl_exp,
                'proses' => $r->proses,
                'desa' => $r->desa ?? '-',
            ];
        });

    return response()->json($rows);
}

    // Data Adopsi admin (paritas "Admin | Data Adoption" web lama):
    // seluruh baris data_adopsi + atribut pohon & nama donatur.
    // idpohon tidak unik di data_pohon → groupBy data_adopsi.id + MIN()
    // (pola allcertificate). Tagging = pohon sudah di-tag petugas.
    public function adopsilist(){
        $rows=Dataadopsi::leftJoin('member', 'member.id', '=', 'data_adopsi.pengasuh')
            ->leftJoin('data_pohon', 'data_pohon.idpohon', '=', 'data_adopsi.idpohon')
            ->groupBy('data_adopsi.id')
            ->orderByDesc('data_adopsi.id')
            ->selectRaw("data_adopsi.id, data_adopsi.desa, data_adopsi.idpohon, data_adopsi.nama, member.name as donatur, MIN(data_pohon.diameter) as diameter, MIN(data_pohon.localname) as localname, (MIN(data_pohon.adopted) = 'adopted') as tagged, data_adopsi.certnum, data_adopsi.dur, data_adopsi.price, data_adopsi.cur, data_adopsi.methode, data_adopsi.tgl_adopt, data_adopsi.tgl_exp, data_adopsi.invoice, data_adopsi.proses, data_adopsi.mitra_id")
            ->get()
            ->map(function ($r) {
                return [
                    'id' => $r->id,
                    'desa' => $r->desa,
                    'idpohon' => $r->idpohon,
                    'nama' => $r->nama,
                    'donatur' => $r->donatur,
                    'diameter' => $r->diameter !== null ? (int)$r->diameter : null,
                    'localname' => $r->localname,
                    'tagged' => $r->tagged ? 1 : 0,
                    'certnum' => $r->certnum,
                    'dur' => $r->dur !== null ? (int)$r->dur : null,
                    'price' => $r->price !== null ? (int)$r->price : null,
                    'cur' => $r->cur ?: 'IDR',
                    'methode' => $r->methode,
                    'tgl_adopt' => $r->tgl_adopt,
                    'tgl_exp' => $r->tgl_exp,
                    'invoice' => $r->invoice,
                    'proses' => $r->proses,
                    'mitra_id' => $r->mitra_id ? (int) $r->mitra_id : null,
                'program_id' => $r->program_id ? (int) $r->program_id : null,
                ];
            });

        return response()->json($rows);
    }

    // Ringkasan harga pohon per lokasi (paritas "Admin | Data Trees Price"
    // web lama): hitungan pohon per desa × harga × status. Status NULL
    // dibaca 'adopted' (pola mapTree web).
    public function reportprice(){
        $rows=DB::table('data_pohon')
            ->selectRaw("desa, harga, IFNULL(adopted,'adopted') as status, COUNT(*) as jml")
            ->groupByRaw("desa, harga, IFNULL(adopted,'adopted')")
            ->orderBy('desa')
            ->get()
            ->map(function ($r) {
                return [
                    'desa' => $r->desa,
                    'harga' => (int)$r->harga,
                    'status' => $r->status,
                    'jml' => (int)$r->jml,
                ];
            });

        return response()->json($rows);
    }

    // Koreksi baris adopsi (nama penerima, certnum, durasi, donasi, metode,
    // tanggal). Field di-assign satu per satu — fillable Dataadopsi tidak
    // memuat nama & tgl_exp sehingga mass assignment akan senyap membuangnya.
    public function editadopsi(Request $request){
        $data = Dataadopsi::find($request->id);
        if (!$data) {
            return response()->json(['value' => 404, 'pesan' => 'Data adopsi tidak ditemukan']);
        }
        $certnumLama = trim((string) $data->certnum);
        $data->nama = $request->input('nama', $data->nama);
        // Nama sertifikat yang sudah dipisah dari nama tagging ikut dikoreksi
        // agar perubahan admin tetap tampil di sertifikat.
        if ($request->has('nama') && trim((string) $data->nama_sertifikat) !== '') {
            $data->nama_sertifikat = $data->nama;
        }
        $data->certnum = $request->input('certnum', $data->certnum);
        $data->dur = $request->input('dur', $data->dur);
        $data->price = $request->input('price', $data->price);
        $data->methode = $request->input('methode', $data->methode);
        $data->tgl_adopt = $request->input('tgl_adopt', $data->tgl_adopt);
        $data->tgl_exp = $request->input('tgl_exp', $data->tgl_exp);
        $data->update();

        // Nama diubah tanpa certnum baru → baris yang kini beda penerima
        // dari baris lain bernomor sama mendapat nomor sendiri.
        if ($request->has('nama') && trim((string) $data->certnum) === $certnumLama) {
            $this->pisahkanCertnumBila($data);
        }

        return response()->json(['value' => 200, 'pesan' => 'Data adopsi berhasil diperbarui']);
    }

    // Hapus baris adopsi; bila tidak ada baris adopsi lain untuk pohon yang
    // sama, pohon dikembalikan ke available (data_pohon.nama NOT NULL → '').
    public function hapusadopsi(Request $request){
        $data = Dataadopsi::find($request->id);
        if (!$data) {
            return response()->json(['value' => 404, 'pesan' => 'Data adopsi tidak ditemukan']);
        }
        $idpohon = $data->idpohon;
        Pembayarantagging::where('idadopsi', $data->id)->delete();
        $data->delete();

        $masihAda = Dataadopsi::where('idpohon', $idpohon)->exists();
        if (!$masihAda) {
            Pohon::where('idpohon', $idpohon)->update([
                'adopted' => 'available',
                'pengasuh' => null,
                'nama' => '',
                'invoice' => null,
                'tgl_adopt' => null,
            ]);
        }

        return response()->json(['value' => 200, 'pesan' => 'Data adopsi berhasil dihapus']);
    }

    // ===================== Backup database =====================
    // Route API ini flat tanpa auth (gaya mobile), sedangkan dump memuat
    // seluruh data termasuk hash password member → SEMUA endpoint backup
    // wajib header X-Backup-Token yang cocok dgn env BACKUP_TOKEN.

    private function backupDir(){
        $dir = storage_path('app/backups');
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        return $dir;
    }

    private function cekBackupToken(Request $request){
        $token = env('BACKUP_TOKEN');
        if (!$token) {
            return response()->json(['value' => 503, 'pesan' => 'BACKUP_TOKEN belum diatur di server'], 503);
        }
        if ($request->header('X-Backup-Token') !== $token) {
            return response()->json(['value' => 401, 'pesan' => 'Token backup tidak valid'], 401);
        }
        return null;
    }

    private function namaBackupValid($file){
        return is_string($file) && preg_match('#^pohonasuh2-\d{8}-\d{6}\.sql\.gz$#', $file) === 1;
    }

    public function backuplist(Request $request){
        if ($res = $this->cekBackupToken($request)) return $res;
        $files = glob($this->backupDir().'/*.sql.gz') ?: [];
        usort($files, fn ($a, $b) => strcmp(basename($b), basename($a)));
        $out = array_map(function ($f) {
            return [
                'name' => basename($f),
                'size' => filesize($f),
                'tanggal' => date('Y-m-d H:i:s', filemtime($f)),
            ];
        }, $files);
        return response()->json(['value' => 200, 'files' => $out]);
    }

    // Dump PHP murni (tanpa exec mysqldump agar portabel di hosting):
    // SHOW CREATE TABLE + INSERT batch 100 baris, ditulis streaming ke
    // gzip. NULL jadi literal NULL; nilai lain via PDO::quote.
    public function backupcreate(Request $request){
        if ($res = $this->cekBackupToken($request)) return $res;

        $name = 'pohonasuh2-'.date('Ymd-His').'.sql.gz';
        $path = $this->backupDir().'/'.$name;
        $pdo = DB::connection()->getPdo();
        $gz = gzopen($path, 'wb9');
        if (!$gz) {
            return response()->json(['value' => 500, 'pesan' => 'Gagal menulis file backup'], 500);
        }

        gzwrite($gz, "-- Backup database pohonasuh2\n-- Dihasilkan ".date('Y-m-d H:i:s')."\n\n");
        gzwrite($gz, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")
            ->fetchAll(\PDO::FETCH_COLUMN, 0);
        foreach ($tables as $table) {
            $safe = str_replace('`', '``', $table);
            $create = $pdo->query("SHOW CREATE TABLE `{$safe}`")->fetch(\PDO::FETCH_NUM);
            gzwrite($gz, "DROP TABLE IF EXISTS `{$safe}`;\n".$create[1].";\n\n");

            $rows = $pdo->query("SELECT * FROM `{$safe}`");
            $cols = null;
            $batch = [];
            while ($row = $rows->fetch(\PDO::FETCH_ASSOC)) {
                if ($cols === null) {
                    $cols = '`'.implode('`,`', array_map(fn ($c) => str_replace('`', '``', $c), array_keys($row))).'`';
                }
                $vals = implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row));
                $batch[] = '('.$vals.')';
                if (count($batch) >= 100) {
                    gzwrite($gz, "INSERT INTO `{$safe}` ({$cols}) VALUES\n".implode(",\n", $batch).";\n");
                    $batch = [];
                }
            }
            if ($batch) {
                gzwrite($gz, "INSERT INTO `{$safe}` ({$cols}) VALUES\n".implode(",\n", $batch).";\n");
            }
            gzwrite($gz, "\n");
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);

        return response()->json(['value' => 200, 'file' => $name, 'size' => filesize($path)]);
    }

    public function backupfile(Request $request){
        if ($res = $this->cekBackupToken($request)) return $res;
        $file = (string) $request->query('file', '');
        if (!$this->namaBackupValid($file)) {
            return response()->json(['value' => 400, 'pesan' => 'Nama file tidak valid'], 400);
        }
        $path = $this->backupDir().'/'.$file;
        if (!is_file($path)) {
            return response()->json(['value' => 404, 'pesan' => 'File backup tidak ditemukan'], 404);
        }
        return response()->download($path, $file, ['Content-Type' => 'application/gzip']);
    }

    public function backupdelete(Request $request){
        if ($res = $this->cekBackupToken($request)) return $res;
        $file = (string) $request->input('file', '');
        if (!$this->namaBackupValid($file)) {
            return response()->json(['value' => 400, 'pesan' => 'Nama file tidak valid'], 400);
        }
        $path = $this->backupDir().'/'.$file;
        if (!is_file($path)) {
            return response()->json(['value' => 404, 'pesan' => 'File backup tidak ditemukan'], 404);
        }
        unlink($path);
        return response()->json(['value' => 200, 'pesan' => 'Backup berhasil dihapus']);
    }

  // Pencarian global admin panel: LIKE per entitas, dibatasi 6 baris/grup.
  // LIKE '%q%' tak memakai index → LIMIT wajib agar tetap ringan.
  public function globalsearch(Request $request){
    $q=trim((string)$request->input('q'));
    $kosong=['pohon'=>[],'member'=>[],'sertifikat'=>[],'order'=>[],'blog'=>[],'desa'=>[]];
    if (mb_strlen($q)<2){
      return response()->json($kosong);
    }
    $like='%'.$q.'%';
    $lim=10;

    // Panel mitra: batasiresults ke data milik mitra yang login.
    $idmember=(int)$request->input('idmember', 0);
    $mitraId=0;
    if ($idmember > 0) {
      $m=Member::find($idmember);
      if ($m) $mitraId=(int)($m->mitra_id ?? 0);
    }

    $pohonQuery=Pohon::query();
    if ($mitraId > 0) $pohonQuery->where('mitra_id', $mitraId);
    $pohon=$pohonQuery->where(function($w) use ($like){
        $w->where('idpohon','like',$like)
          ->orWhere('localname','like',$like)
          ->orWhere('species','like',$like)
          ->orWhere('desa','like',$like);
      })
      ->orderBy('idpohon')->limit($lim)
      ->get(['id','idpohon','localname','species','desa','adopted','mitra_id']);

    $memberQuery=Member::query();
    if ($idmember > 0) $memberQuery->where('id', $idmember);
    $member=$memberQuery->where(function($w) use ($like){
        $w->where('name','like',$like)
          ->orWhere('emaile','like',$like)
          ->orWhere('hp','like',$like);
      })
      ->orderByDesc('id')->limit($lim)
      ->get(['id','name','emaile','hp','admin','aktif']);

    // idpohon tidak unik di data_pohon → pola allcertificate:
    // groupBy data_adopsi.id + leftJoin + agregat MIN().
    $sertifikat=Dataadopsi::join('member','member.id','=','data_adopsi.pengasuh')
      ->leftJoin('data_pohon','data_pohon.idpohon','=','data_adopsi.idpohon')
      ->when($mitraId > 0, function($w) use ($mitraId){ $w->where('data_adopsi.mitra_id', $mitraId); })
      ->whereNotNull('data_adopsi.certnum')
      ->where('data_adopsi.certnum','!=','')
      ->where(function($w) use ($like){
        $w->where('data_adopsi.certnum','like',$like)
          ->orWhere('data_adopsi.invoice','like',$like);
      })
      ->groupBy('data_adopsi.id')
      ->orderByDesc('data_adopsi.id')
      ->limit($lim)
      ->selectRaw('data_adopsi.id, data_adopsi.certnum, member.name as nama, data_adopsi.idpohon, MIN(data_pohon.localname) as localname, data_adopsi.invoice')
      ->get();

    $orderQuery=Confirmasi::query();
    if ($mitraId > 0) {
      $invoiceMitra=Dataadopsi::where('mitra_id', $mitraId)->pluck('invoice')->filter()->unique()->values()->all();
      $orderQuery->whereIn('invoice', $invoiceMitra);
    }
    $order=$orderQuery->where(function($w) use ($like){
        $w->where('invoice','like',$like)
          ->orWhere('name','like',$like);
      })
      ->orderByDesc('id')->limit($lim)
      ->get(['id','invoice','name','price','confirmation','tanggal']);

    $blog=Blog::where('name','like',$like)
      ->orWhere('deskripsi','like',$like)
      ->orderByDesc('id')->limit($lim)
      ->get(['id','name','kategori']);

    $desa=Desa::where('nama','like',$like)
      ->orderBy('nama')->limit($lim)
      ->get(['id','nama','provinsi']);

    return response()->json([
      'pohon'=>$pohon,
      'member'=>$member,
      'sertifikat'=>$sertifikat,
      'order'=>$order,
      'blog'=>$blog,
      'desa'=>$desa,
    ]);
  }


  public function updateprosestaging(Request $request){
    $id=$request->id;
    //$idpohon=$request->idpohon;



    $data=Dataadopsi::find($id);
    $idpohon=$data->idpohon;
    $iduser=$data->pengasuh;

    $caritokenmember=Member::where('id',$iduser)->first();
    $tokennotif=$caritokenmember->id_token;
    $data->proses=2;
    $data->update();
    
     $data=new Pesan();
        $data->idmember=$iduser;
        $data->pesan="Pohon Anda Sedang Dalam Proses Taging";
        $data->pesan_en="Your tree is in the tagging process";
        $data->link='/pohon/' . rawurlencode($idpohon);
        $data->status="noread";
        $data->save();
    
    
    /*
 
    $apiURL = 'https://fcm.googleapis.com/fcm/send';
    $body = [
        'to' => $tokennotif,
        'notification' => [
           'body' => "Selamat Pohon anda telah selesai di taging certificat anda dapat di download",
            "title"=> "Certificat Received"
        ],
    ];
    $headers = [
        'Authorization' => 'key=AAAAjVblOiw:APA91bEf3x2qPUYsTXSlyTWoBDQ8h0W_H71un6ro5BvFWhH2zJL6Z0Yrawp3Df8JpHpMbOObZcVewb8WANeda2AqSURsGh3oD3V3U5WhbNYPos708mYGjdOCZfrWzCuLLKbpwzV_YhIM',
        'Content-Type' => 'application/json'
    ];

    $response = Http::withHeaders($headers)->post($apiURL, $body);
    $statusCode = $response->status();
*/



  }
    
    
    
    
    
    
    
    public function feedesa(Request $request){
           $caridesa=Desa::where('id',$request->id)->first();
          if($caridesa){
                $namadesa=$caridesa->nama;
          }else{
                $namadesa="";
          }
          
            // Tanpa join data_pohon: idpohon tidak unik di sana → sum bisa
            // terhitung ganda. desa sudah ada di data_adopsi.
            $jumlahbayar=Dataadopsi::where([['proses',3],['desa',$namadesa]])
            ->sum('price');

        return response()->json([
                'value'=>'200',
                'jumlah' =>$jumlahbayar,
        ]);
                

      
    
    }
    
      
  public function reportdesa(Request $request){
    
    $caridesa=Desa::where('id',$request->id)->first();
    if($caridesa){
        $namadesa=$caridesa->nama;
    }else{
        $namadesa="";
    }
    
    
    
    
    
    
    // idpohon tidak unik di data_pohon → join mem-fan-out baris adopsi.
    // GROUP BY data_adopsi.id + MIN() utk kolom pohon (pola allcertificate).
    $data=Dataadopsi::join('data_pohon','data_adopsi.idpohon','=','data_pohon.idpohon')
      ->where('data_adopsi.desa',$namadesa)
      ->whereIn('data_adopsi.proses',[1,2,3])
      ->groupBy('data_adopsi.id')
      ->orderBy('data_adopsi.proses','desc')
    ->selectRaw('data_adopsi.*, MIN(data_pohon.localname) as localname, MIN(data_pohon.foto_pohon) as foto_pohon, MIN(data_pohon.latitude) as latitude, MIN(data_pohon.longitude) as longitude, MIN(data_pohon.diameter) as diameter, MIN(data_pohon.tinggi) as tinggi, MIN(data_pohon.keliling) as keliling')
    ->get();
    if(count($data)>0){
      // Hindari N+1 query: 6.000 baris × 2 query membuat endpoint ~11 detik.
      $pengasuhIds = $data->pluck('pengasuh')->filter()->unique()->values()->all();
      $namaPengasuhMap = Member::whereIn('id', $pengasuhIds)->pluck('name', 'id');
      $kodePohon = $data->pluck('idpohon')->filter()->unique()->values()->all();
      $expMap = Dataadopsi::whereIn('idpohon', $kodePohon)
          ->orderBy('id')
          ->get(['idpohon', 'tgl_exp'])
          ->keyBy('idpohon')
          ->map(function ($r) { return $r->tgl_exp; });
      $namaPengasuhArr = $namaPengasuhMap->all();
      $expArr = $expMap->all();
      $items = array();
      foreach ($data as $k) {
        $b['id'] = $k->id;
        $b['idpohon'] = $k->idpohon;
        $b['pengasuh']=$k->pengasuh;
        $b['nama']=$k->nama;
        $b['price']=$k->price;
        $b['cur']=$k->cur;
        $b['methode']=$k->methode;
        $b['tgl_adopt']=$k->tgl_adopt;
        $b['gfrom']=$k->gfrom;
        $b['certnum']=$k->certnum;
        $b['dur']=$k->dur;
        $b['memo']=$k->memo;
        $b['admin']=$k->admin;
        $b['proses']=$k->proses;
        $b['invoice']=$k->invoice;
       
       
       $cekconfirm=Confirmasi::where('invoice',$k->invoice)->first();
          if($cekconfirm){
        $confirm=$cekconfirm->confirmation;
        
        $ambilnamaconfirmasi=Member::where('id',$cekconfirm->confirmationBy)->first();
        if($ambilnamaconfirmasi){
        $namanya=$ambilnamaconfirmasi->name;    
        }else{
            $namanya="";
        }
        
        
        
        $confirmBy=$cekconfirm->confirmationBy;
        
        }else{
            $confirm="";    
        }
        
        $idconfirmasi=Confirmasi::where('invoice',$k->invoice)->first();
          if($idconfirmasi){
        $confirmid=$idconfirmasi->id;    
        }else{
            $confirmid="";    
        }
        $b['confirmasiBy']=$namanya;        
        $b['confirmasi']=$confirm;
        $b['localname']=$k->localname;
        $b['created_at']=$k->created_at->format('d-M-Y h:m:s');
        $b['foto_pohon']=$k->foto_pohon;
        $b['latitude']=$k->latitude;
        $b['longitude']=$k->longitude;
        $b['diameter']=$k->diameter;
        $b['tinggi']=$k->tinggi;
        $b['keliling']=$k->keliling;
        $b['tgl_exp']=$k->tgl_exp;
        
        
        $carifototransaksi=Confirmasi::where('invoice',$k->invoice)->first();
        
        if($carifototransaksi){
        $foto=$carifototransaksi->foto;    
        }else{
            $foto="";    
        }
        
         $cariid=Confirmasi::where('invoice',$k->invoice)->first();
        
        if($cariid){
        $idnya=$cariid->id;    
        }else{
            $idnya="";    
        }
        
        $b['foto']=$foto;
        $b['idconfirmasi']=$idnya;
        
         $cekfoto=Confirmasi::where('invoice',$k->invoice)->first();
          if($cekfoto){
        $fotopembayaran=$cekfoto->foto;    
        }else{
            $fotopembayaran="";    
        }
         
         
        // dd($cekfoto);
       
          $b['fotopembayaran']=$fotopembayaran;
          $b['desa']=$k->desa;
          $b['confirmasiid']=$confirmid;
        

        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }

  }
    
     
  public function getnoted(Request $request){
   $data=Detailimage::where('idorder',$request->idorder)->first();
    if($data){
    
      return response()->json(
            [
              'message'=> $data->note,
              'value'=>200 
            ]
            );
     
    }else{
        
      return response()->json(
            [
              'message'=> '-',
              'value'=>200 
            ]
            );
 
    }
    

  }
    
  public function updatenoted(Request $request){
   if($r = $this->guardAccTagging($request->idorder)) return $r;
   $data=Detailimage::where('idorder',$request->idorder)->get();
   if(count($data)>0){
    foreach ($data as $k) {
      $do=Detailimage::find($k->id);
      $do->note=$request->note;
      $do->update();

    }
      return response()->json(
            [
              'message'=> 'Update Note Sukses',
              'value'=>200
            ]
            );
  }else {
    // Belum ada baris foto utk order ini → buat baris catatan saja
    // (urlnya null, tidak tampil sebagai foto di getdetailimage).
    $baru=new Detailimage();
    $baru->idorder=$request->idorder;
    $baru->note=$request->note;
    $baru->save();
      return response()->json(
            [
              'message'=> 'Update Note Sukses',
              'value'=>200
            ]
            );
  }

  }
    
    
    
     public function setPohonremove(Request $request){
         $data=Pohon::find($request->id);
         
        $data->highlight=null;
        $data->update();
          return response()->json(
            [
              'message'=> 'Update Pohon Sukses',
              'value'=>200 
            ]
            );
    }
    
    public function setPohonhighlight(Request $request){
         $data=Pohon::find($request->id);
        $data->highlight=2;
        $data->update();
          return response()->json(
            [
              'message'=> 'Update Pohon Sukses',
              'value'=>200 
            ]
            );
    }
    
    public function setPohonterbaik(Request $request){
        $data=Pohon::find($request->id);
        $data->highlight=1;
        $data->update();
          return response()->json(
            [
              'message'=> 'Update Pohon Terbaik Sukses',
              'value'=>200 
            ]
            );
        
        
    }
 
  public function mypesanupdate(Request $request){
        $data=Pesan::find($request->id);
        $data->status="read";
        $data->update();
      
  } 
 
  public function mypesandelete(Request $request){
        $data=Pesan::where('id',$request->id);
        if($data){
          $data->delete();
          return response()->json(
            [
              'message'=> 'Delete Success',
              'code'=>200 
            ]
            );
        }else{
          return response()->json(
            [
              'message'=> "Data dengan ID = $request->id Tidak Ditemukan",
              'code'=>404
            ]
            );
        }
      
  }    
    
 
  public function listPesanku(Request $request){
      $cek=Pesan::where('idmember',$request->idmember)->get();
        if(count($cek)>0){
                    $items = array();
            foreach($cek as $k){
            $b['id']=$k->id;
            $b['pesan']=$k->pesan;
            // terjemahan Inggris utk situs web (null → web fallback teks
            // Indonesia); created_at mentah agar web format per bahasa
            $b['pesan_en']=$k->pesan_en;
            // path tujuan notifikasi (null = tanpa halaman tujuan)
            $b['link']=$k->link;
            $b['status']=$k->status;
            // bulan singkat Indonesia (Okt) — pola legacy memakai nama bulan
            // Inggris (Oct) yang tampil asing bagi pengguna
            $b['tanggal']=$k->created_at ? $k->created_at->locale('id')->translatedFormat('d M Y, H:i') : null;
            $b['created_at']=$k->created_at ? $k->created_at->toDateTimeString() : null;
            array_push($items, $b);
            }
          return response()->json($items);
      }else {
        $items = array();
        array_push($items);
        return response()->json($items);
      }
      
  }    
    
  public function getPesanku(Request $request){
      $cek=Pesan::where([['idmember',$request->idmember],['status','noread']])->get();
      $jumlahpesan=0;
      if($cek){
          $data=Pesan::where([['idmember',$request->idmember],['status','noread']])->count();
            $jumlahpesan=$data;  
        return response()->json([
                'value'=>'200',
                'jumlah' =>$jumlahpesan,
        ]);
      }else{
          return response()->json([
                'value'=>'205',
                'jumlah' =>0,
        ]);
      }
      
  }
    
    public function pesanNotif(Request $request){
        $data=new Pesan();
        $data->idmember=$request->input("idmember");
        $data->pesan=$request->input("pesan");
        $data->status="noread";
        $data->save();
    }
    
    public function hapustransaksitidakjadi(Request $request){
      $conf = Confirmasi::find($request->id);
      if (!$conf) {
        return response()->json(['value'=>'404','pesan'=>'Transaksi tidak ditemukan'], 404);
      }
      // Kembalikan pohon ke pool, hapus adopsi, lalu hapus invoice juga —
      // supaya tidak menyisakan invoice "menunggu" dengan 0 pohon.
      foreach (Dataadopsi::where('invoice', $conf->invoice)->get() as $j) {
        Pohon::where('idpohon', $j->idpohon)->update([
          'adopted' => 'available',
          'mitra_id' => null,
          'reserved_name' => null,
          'reserved_at' => null,
          'reserved_admin' => 0,
          'tgl_pesan' => null,
        ]);
        $j->delete();
      }
      $conf->delete();
      return response()->json(['value'=>'200','pesan'=>'Transaksi dibatalkan']);
    }
    
    
    public function mytreesgroup(Request $request){
      $iduser=$request->iduser;
      // idpohon tak unik di data_pohon → dedup MIN(id) agar join 1:1 (anti fan-out)
      $data=Dataadopsi::join(
          DB::raw('(SELECT idpohon, MIN(id) AS pmin_id FROM data_pohon GROUP BY idpohon) pmin'),
          'data_adopsi.idpohon','=','pmin.idpohon')
      ->join('data_pohon','data_pohon.id','=','pmin.pmin_id')
     // ->join('desa','data_adopsi.desa','=','desa.nama')
      ->where('data_adopsi.pengasuh',$iduser)
      ->get(['data_adopsi.*','data_pohon.localname','data_pohon.foto_pohon']);
      if(count($data)>0){
        // Label tampilan desa (kelola lokasi, mis. "Pondok Parian Lunang") —
        // data_adopsi.desa menyimpan nama internal satu kata.
        $labelDesa = Desa::pluck('label', 'nama');
        $items = array();
        foreach ($data as $k) {
          $b['id'] = $k->id;
          $b['idpohon'] = $k->idpohon;
          $b['pengasuh']=$k->pengasuh;
          $b['nama']=$this->namaSertifikat($k);
          $b['nama_tagging']=$k->nama;
          $b['nama_sertifikat']=$k->nama_sertifikat;
          $b['price']=$k->price;
          $b['cur']=$k->cur;
          $b['methode']=$k->methode;
          $b['tgl_adopt']=$k->tgl_adopt;
          $b['gfrom']=$k->gfrom;
          $b['certnum']=$k->certnum;
          $b['dur']=$k->dur;
          $b['memo']=$k->memo;
          $b['admin']=$k->admin;
          $b['proses']=$k->proses;
          $b['invoice']=$k->invoice;
          $b['localname']=$k->localname;
          $b['created_at']=$k->created_at->format('d-M-Y h:m:s');
          $b['foto_pohon']=$k->foto_pohon;
          $b['desa']=$k->desa;
          $b['desa_label']=$labelDesa->get($k->desa) ?: $k->desa;
          $b['tgl_exp']=$k->tgl_exp;
          $cekconfirm=Confirmasi::where('invoice',$k->invoice)->first();
          if($cekconfirm){
              $a=$cekconfirm->confirmation;
          }else{
              $a="";
          }
       
          $b['confirm']=$a;
          
          
          array_push($items, $b);
        }
        return response()->json($items);
      }else {
        $items = array();
        array_push($items);
        return response()->json($items);
      }




    }
    
    
    


  public function mycertificate(Request $request){
      
      $data=Confirmasi::where('idpengasuh',$request->idpengasuh)
      ->orderByDesc('id')
       ->get();
   
        if(count($data)>0){
                 $items = array();
                 // preload info desa (kecamatan/kabupaten/provinsi) untuk
                 // hindari query per baris
                 $namaDesa = Dataadopsi::whereIn('invoice', $data->pluck('invoice'))
                    ->pluck('desa')->unique()->filter();
                 $infoDesa = Desa::whereIn('nama', $namaDesa)->get()->keyBy('nama');
                 // preload daftar pohon per invoice (blok Adopted Trees di
                 // sertifikat mobile: jenis + Ø + tonase per batang).
                 $pohonPerInvoice = Dataadopsi::join('data_pohon', 'data_pohon.idpohon', '=', 'data_adopsi.idpohon')
                    ->whereIn('data_adopsi.invoice', $data->pluck('invoice'))
                    ->groupBy('data_adopsi.invoice', 'data_pohon.idpohon', 'data_pohon.localname', 'data_pohon.species', 'data_pohon.diameter')
                    ->orderBy('data_pohon.idpohon')
                    ->get(['data_adopsi.invoice', 'data_pohon.idpohon', 'data_pohon.localname', 'data_pohon.species', 'data_pohon.diameter'])
                    ->groupBy('invoice');
                 foreach ($data as $k) {
                 $b['id'] = $k->id;
                 $b['invoice'] = $k->invoice;
                 $b['price'] = $k->price;
                 $b['tanggal'] = $k->tanggal;
                 $b['jml_pohon'] = $k->jml_pohon;
                 $b['foto'] = $k->foto;
                 $b['confirmation'] = $k->confirmation;
                $da=Dataadopsi::where('data_adopsi.invoice',$k->invoice)
                ->first();
                if($da){
                    $b['tgl_exp'] = $da->tgl_exp;
                    $b['desa'] = $da->desa;
                    $b['memo'] = $da->memo;
                    $b['tgl_adopt'] = $da->tgl_adopt;
                    $b['nama'] = $this->namaSertifikat($da);
                    $b['nama_tagging'] = $da->nama;
                    $b['certnum'] = $da->certnum;
                    $dv = $infoDesa->get($da->desa);
                    $b['kecamatan'] = $dv->kecamatan ?? '-';
                    $b['kabupaten'] = $dv->kabupaten ?? '-';
                    $b['provinsi'] = $dv->provinsi ?? '-';

                }else{
                    $b['tgl_exp'] = "-";
                }
                 $b['pohon_list'] = ($pohonPerInvoice[$k->invoice] ?? collect())->map(function ($p) {
                    return [
                        'idpohon' => $p->idpohon,
                        'localname' => $p->localname,
                        'species' => $p->species,
                        'diameter' => (int) $p->diameter,
                        'tonase' => $this->tonaseDariDiameter($p->diameter),
                    ];
                 })->values()->all();
                 array_push($items, $b);
        }
        return response()->json($items);
        }else {
            $items = array();
            array_push($items);
            return response()->json($items);
        }
  }








public function updateduration(Request $request){
    
    $data=Tobasket::where('id_member',$request->input('id_member'))->get();
     if(count($data)>0){
                 $items = array();
                 foreach ($data as $k) {
                 $carihargapohon=Pohon::where('idpohon',$k->id_pohon)->first();
                 if($carihargapohon){
                     $hargapohon=$carihargapohon->harga;
                 }else{
                     $hargapohon=0;
                 }
                     
                 $b['id'] = $k->id;
                 $b['y']=$k->y;
                 $ab=Tobasket::where('id',$k->id)->first();
                 
                 $ab->y=$request->input('duration');
                
                 
                 $harga=$hargapohon*$request->input('duration');
                 $ab->subtotal=$harga;
                 $ab->update();
                 $b['pesan']="Berhasil Update";
                // $b['harganya']=$hargapohon;
                
                 
                 array_push($items, $b);
        }
        return response()->json($items);
        }else {
            $items = array();
            array_push($items);
            return response()->json($items);
        }
}

  public function testjson(Request $request){

    $data = request()->all();
    foreach ($data as $key => $value) {
        $simpan=new Testjson();
        $simpan->name=$value['name'];
        $simpan->qty=$value['qty'];
        $simpan->save();
    }
     
  }
  
  public function updatememo(Request $request){
      $id=$request->input('id');
      $invoice=$request->input('invoice');
      $ab=Dataadopsi::where('invoice',$invoice)->get();
      if(count($ab)>0){
         foreach ($ab as $k) {
    
      $data=Dataadopsi::find($k->id);
      $data->memo=$request->input('memo');
      $data->nama=$request->input('nama');
      // Sertifikat hadiah pasca-tagging memakai nama_sertifikat sebagai
      // override — koreksi admin harus ikut memperbarui nama yang tercetak.
      if (trim((string) $data->nama_sertifikat) !== '') {
        $data->nama_sertifikat = $data->nama;
      }
      $data->update();
         }
      }
        return response()->json(
                        [
                          'message'=> "Succes update",
                          'code'=>200 
                        ]
                     );
     
   
                     
                     
      
  }
  
  // Detail satu invoice untuk halaman koreksi nama/memo admin web:
  // nama & memo per invoice dipakai di sertifikat (sertifikatpublik).
  public function orderbyinvoice(Request $request){
      $invoice=$request->input('invoice');
      $rows=Dataadopsi::join('data_pohon','data_pohon.idpohon','=','data_adopsi.idpohon')
        ->where('data_adopsi.invoice',$invoice)
        ->groupBy('data_adopsi.id')
        ->orderBy('data_adopsi.id')
        ->selectRaw('data_adopsi.id, data_adopsi.invoice, data_adopsi.idpohon, data_adopsi.nama, data_adopsi.memo, data_adopsi.pengasuh, data_adopsi.proses, data_adopsi.price, data_adopsi.tgl_adopt, data_adopsi.tgl_exp, MIN(data_pohon.localname) as localname, MIN(data_pohon.desa) as desa')
        ->get()
        ->map(function($r){
            $carimember=Member::where('id',$r->pengasuh)->first();
            return [
                'id'=>$r->id,
                'invoice'=>$r->invoice,
                'idpohon'=>$r->idpohon,
                'localname'=>$r->localname ?? '-',
                'desa'=>$r->desa ?? '-',
                'nama'=>$r->nama,
                'nama_member'=>$carimember ? $carimember->name : '-',
                'memo'=>$r->memo,
                'proses'=>$r->proses,
                'price'=>$r->price,
                'tgl_adopt'=>$r->tgl_adopt,
                'tgl_exp'=>$r->tgl_exp,
            ];
        });
      return response()->json($rows);
  }

  public function verivication(Request $request){
       $data=Confirmasi::find($request->id);
       if(!$data){
                  return response()->json(
                        [
                          'message'=> "Confirmation Not Found",
                          'code'=>404
                        ]
                     );
       }
       // Idempoten: order yang sudah 'yes' (admin lain / webhook Mayar) tidak
       // diverifikasi ulang — dulu klik "Verifikasi" berulang tetap mengirim
       // Pesan + push sehingga donatur menerima notifikasi identik berkali-kali.
       if($data->confirmation==="yes"){
                  return response()->json(
                        [
                          'message'=> "Succes Verivication",
                          'code'=>200
                        ]
                     );
       }
       // order 'cancel' (batal admin / kedaluwarsa) sudah kehilangan data
       // adopsinya (pohon dikembalikan) — memaksa 'yes' hanya meninggalkan
       // order rusak tanpa pohon.
       if($data->confirmation==="cancel"){
                  return response()->json(
                        [
                          'message'=> "Order sudah dibatalkan",
                          'code'=>409
                        ]
                     );
       }
                 $data->confirmation="yes";
                 $data->confirmationBy=$request->iduser;
                 $data->update();
                 //memberikan informasi bila status pembayaranya sudah di verifikasi
        $cariidpengasuh=Confirmasi::where('id',$request->id)->first();
                 
                 
                   $data=new Pesan();
        $data->idmember=$cariidpengasuh->idpengasuh;
        $data->pesan="Selamat, pembayaran Anda telah diverifikasi";
        $data->pesan_en="Congratulations, your payment has been verified";
        $data->link='/dashboard';
        $data->status="noread";
        $data->save();
        $this->kirimPush($cariidpengasuh->idpengasuh, 'Pembayaran Terverifikasi', 'Selamat, pembayaran Anda telah diverifikasi');

        // terbitkan nomor sertifikat untuk order yang baru diverifikasi
        $this->isiCertnum($cariidpengasuh->invoice);

        // Verifikasi pembayaran = adopsi aktif — tandai pohon sebagai adopted
        // agar tampil “Teradopsi” di publik (sebelumnya tetap “Dipesan” karena
        // tidak pernah diupdate).
        $pohonCodes = Dataadopsi::where('invoice', $cariidpengasuh->invoice)
          ->pluck('idpohon')->unique()->values()->all();
        if (count($pohonCodes) > 0) {
          Pohon::whereIn('idpohon', $pohonCodes)->update(['adopted' => 'adopted']);
        }

        // Pohon dari reservasi admin yang dibayar bukan lagi "Dipesan Admin"
        // — statusnya mengikuti alur order biasa (reserved → adopted saat
        // tagging selesai). Order publik tak terpengaruh (flag-nya memang 0).
        foreach (Dataadopsi::where('invoice', $cariidpengasuh->invoice)->pluck('idpohon')->unique() as $kode) {
          Pohon::where('idpohon', $kode)->where('reserved_admin', 1)
            ->update(['reserved_admin' => 0, 'reserved_name' => null]);
        }

                     return response()->json(
                        [
                          'message'=> "Succes Verivication",
                          'code'=>200
                        ]
                     );
  }

  // Nomor sertifikat: {urut 3 digit}/{kode desa}/{tahun} — mengikuti pola
  // data lama (KPHD-RK/2019, 001/LPHN-SK/2021). Urut = nomor TERBESAR yang
  // sudah terbit utk kode desa+tahun + 1 (bukan hitungan baris — nomor bisa
  // bolong bila sertifikat diterbitkan ulang, hitungan akan menabrak nomor
  // yang sudah dipakai).
  private function urutCertnum($kode, $tahun){
    return 1 + (int) Dataadopsi::where('certnum', 'like', '%/'.$kode.'/'.$tahun)
      ->selectRaw("COALESCE(MAX(CAST(SUBSTRING_INDEX(certnum, '/', 1) AS UNSIGNED)), 0) AS m")
      ->value('m');
  }

  private function certnumBaru($desa){
    // kode cert eksplisit dari kelola lokasi (bila diisi) menang atas derivasi.
    // kode_cert sudah berisi segmen lengkap (LPHN-SK, LPHD-LH, KPHA-RK — pola
    // sertifikat lama 001/LPHN-SK/2021), jadi JANGAN tambah prefix lagi:
    // 'LPHD-'+'LPHN-SK' = 21 karakter meluap kolom certnum varchar(20)
    // (error 1406 → verifikasi 500). Prefix hanya utk kode tanpa lembaga
    // (mis. HA-GG → LPHD-HA-GG, mengikuti 001/LPHD-HA-GG/2026 yg sudah terbit).
    $kodes = trim((string)Desa::where('nama', $desa)->value('kode_cert'));
    if ($kodes !== '') {
      $kode = strtoupper($kodes);
      // Kode yang sudah memuat institusi (mis. HKM-ATM, KPHA-RK) tidak perlu
      // diawali LPHD — hanya kode pendek seperti HA-GG yang mendapat prefix.
      if (!preg_match('/^K?LPH/', $kode) && !preg_match('/-/', $kode)) {
        $kode = 'LPHD-'.$kode;
      }
      // muat varchar(20): 3 urut + '/' + kode + '/' + 4 tahun → kode maks 11
      $kode = substr($kode, 0, 11);
      $tahun = date('Y');
      return sprintf('%03d/%s/%s', $this->urutCertnum($kode, $tahun), $kode, $tahun);
    }
    $kata = preg_split('/\s+/', trim((string)$desa));
    $kode = '';
    foreach ($kata as $k) { $kode .= mb_substr($k, 0, 1); }
    if (mb_strlen($kode) < 2) {
      // nama satu kata (mis. "rantaukermas") → 2 huruf pertama
      $kode = mb_substr(trim((string)$desa), 0, 2);
    }
    $kode = strtoupper($kode !== '' ? $kode : 'XX');
    $tahun = date('Y');
    $kode = 'LPHD-'.$kode;
    return sprintf('%03d/%s/%s', $this->urutCertnum($kode, $tahun), $kode, $tahun);
  }

  // Isi certnum baris data_adopsi satu invoice per DESA + PENERIMA + DURASI:
  // satu order boleh berisi pohon dari beberapa lokasi dan tiap lokasi
  // mendapat sertifikat sendiri (pola legacy — adopsi 7 pohon di 3 desa →
  // 3 sertifikat). Adopsi hadiah (nama penerima lain) juga mendapat lembar
  // sendiri DALAM desa yang sama. Pohon berdurasi beda dipisah pula karena
  // sertifikat hanya memuat satu masa berlaku — digabung, tanggal tercetak
  // menyesatkan (pohon 3 tahun ikut tercetak 1 tahun, atau sebaliknya).
  // Nomor sertifikat untuk adopsi mitra berdasarkan nama program, bukan desa.
  private function certnumBaruProgram($program){
    $raw = trim((string)($program->nama ?? ''));
    $slug = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw ?: 'MITRA'));
    $slug = substr($slug, 0, 6) ?: 'MIT';
    $kode = 'MRP-'.$slug;      // prefix: Mitra Program
    $tahun = date('Y');
    return sprintf('%03d/%s/%s', $this->urutCertnum($kode, $tahun), $kode, $tahun);
  }

  // Urutan nomor tetap per desa (certnumBaru). Grup yang sudah bernomor
  // tidak diterbitkan ulang.
  private function isiCertnum($invoice){
    $rows = Dataadopsi::where('invoice', $invoice)->orderBy('id')->get();
    if ($rows->isEmpty()) return;
    // Jangan biarkan kegagalan penerbitan nomor (mis. kolom meluap) membatalkan
    // respons verifikasi — dulu error 1406 di sini membuat endpoint 500 dan
    // admin mengulang verifikasi berkali-kali. Order tetap 'yes'; nomor
    // sertifikat di-backfill lazy oleh getconfirmasi.
    try {
      // Serialisasi antar proses: verifikasi paralel dua order desa sama
      // bisa menghitung urut kembar (hitung-lalu-tulis tidak atomik) dan
      // dua sertifikat berbeda berbagi nomor.
      $terkunci = DB::statement('SELECT GET_LOCK(?, 5)', ['isi_certnum']);
      try {
        $idsBaru = [];
        $perGrup = $rows->groupBy(function ($r) {
          return $r->desa.'|'.trim((string)$r->nama).'|'.(int)$r->dur;
        });
        $programIds = $rows->pluck('program_id')->filter()->unique()->values();
        foreach ($perGrup as $grp) {
          if (trim((string)$grp->first()->certnum) !== '') continue;
          $certnum = null;
          if ($programIds->isNotEmpty()) {
            $prog = $programIds->first();
            if ($prog && ($prow = ProgramMitra::find($prog))) {
              $certnum = $this->certnumBaruProgram($prow);
            }
          }
          if (!$certnum) $certnum = $this->certnumBaru($grp->first()->desa);
          foreach ($grp as $r) {
            $r->certnum = $certnum;
            $r->save();
            $idsBaru[] = (int)$r->id;
          }
        }

        // Notifikasi hanya untuk nomor yang BARU diterbitkan (idempoten).
        if (!empty($idsBaru)) {
          $rowsBaru = $rows->whereIn('id', $idsBaru);

          // Notifikasi bysystem ke akun mitra (jika ada).
          $mitraIds = $rowsBaru->pluck('mitra_id')->filter()->unique()->values();
          if ($mitraIds->isNotEmpty()) {
            foreach (Member::whereIn('mitra_id', $mitraIds)->get() as $m) {
              try {
                $pesan = new Pesan();
                $pesan->idmember = $m->id;
                $pesan->pesan = 'Sertifikat untuk pesanan Anda telah terbit. Anda dapat mengunduh & membagikannya dari portal mitra.';
                $pesan->pesan_en = 'Your order certificates have been issued. Download and share them from the mitra portal.';
                $pesan->link = '/mitra/sertifikat';
                $pesan->status = 'noread';
                $pesan->save();
                $this->kirimPush($m->id, 'Sertifikat Terbit', 'Sertifikat Anda telah terbit.');
              } catch (\Throwable $e) {
                Log::error('notifikasi isiCertnum-mitra gagal: '.$e->getMessage());
              }
            }
          }

          // Notifikasi email ke pengadopsi (dan akun mitra).
          try {
            $penerima = [];
            // Order mitra tidak mengirim email otomatis ke pengadopsi —
            // mitra mengirim sendiri lewat menu Kirim Sertifikat dengan pesan kustom.
            $adopsiMitra = $rowsBaru->contains(function ($r) {
              return !empty($r->mitra_id) || !empty($r->program_id);
            });
            if (!$adopsiMitra) {
              $pengasuhIds = $rowsBaru->pluck('pengasuh')->filter()->unique()->values();
              foreach (Member::whereIn('id', $pengasuhIds)->get() as $m) {
                $penerima[(int)$m->id] = $m;
              }
            }
            foreach (Member::whereIn('mitra_id', $mitraIds)->get() as $m) {
              $penerima[(int)$m->id] = $m;
            }
            foreach ($penerima as $m) {
              if (empty($m->emaile) || !filter_var($m->emaile, FILTER_VALIDATE_EMAIL)) continue;
              $barisSaya = $rowsBaru->firstWhere('pengasuh', $m->id);
              $certnumEmail = (string)($barisSaya->certnum ?? $rowsBaru->first()->certnum ?? '');
              $link = rtrim((string)env('WEB_URL', 'https://pohonasuh.io'), '/') . '/sertifikat/' . str_replace('%2F', '/', rawurlencode($certnumEmail));
              $html = $this->templateEmail(
                'Sertifikat Anda Telah Terbit',
                'Halo '.htmlspecialchars((string)$m->name, ENT_QUOTES, 'UTF-8').', sertifikat adopsi pohon Anda sudah terbit. Silakan lihat dan unduh sertifikat Anda melalui tombol berikut.',
                'Lihat Sertifikat',
                $link,
                'Jika Anda tidak merasa melakukan adopsi, abaikan email ini.'
              );
              $this->kirimEmailResend($m->emaile, 'Sertifikat Anda Telah Terbit — Pohon Asuh', $html);
            }
          } catch (\Throwable $e) {
            Log::error('email sertifikat terbit gagal: '.$e->getMessage());
          }
        }
      } finally {
        if ($terkunci) DB::statement('SELECT RELEASE_LOCK(?)', ['isi_certnum']);
      }
    } catch (\Throwable $e) {
      Log::error('isiCertnum gagal utk invoice '.$invoice.': '.$e->getMessage());
    }
  }


  // Batas pembayaran order: 1x24 jam sejak order dibuat.
  // Order "Menunggu Pembayaran" (confirmation='no' & belum ada bukti transfer)
  // yang melewati batas dibatalkan otomatis: pohon kembali ke daftar siap
  // adopsi, data adopsi + foto taging dihapus, donatur diberi Pesan + push
  // (pola batalverivication). Dipanggil lazy dari endpoint daftar pohon /
  // getconfirmasi / createinvoice karena VPS tidak punya cron.
  // Jendela 24 jam–7 hari: order legacy yang lebih tua dari 7 hari TIDAK
  // tersentuh (±90 order pending 2018–2023 milik donor lama — membatalkan
  // Invoice mitra juga tunduk pada batas waktu bayar 1×24 jam — expired=cancel.
  private function kedaluwarsaPembayaran(){
    // methode 'Admin' = order reservasi admin — menunggu pembayaran oleh
    // pihak terkait, tidak boleh dibatalkan otomatis 24 jam.
    $konf = Confirmasi::where('confirmation','no')
      ->where('methode','!=','Admin')
      ->where(function($q){ $q->whereNull('foto')->orWhere('foto',''); })
      ->where('created_at','<', now()->subDay())
      ->where('created_at','>', now()->subDays(7))
      ->get();
    foreach ($konf as $k) {
      // Klaim atomik: getconfirmasi / pohon / pohonhighlight / filtertrees
      // memanggil expiry ini hampir bersamaan saat halaman dibuka. Update
      // bersyarat memastikan hanya satu request yang memproses (dan mengirim
      // Pesan) — re-read biasa masih bisa lolos berbarengan.
      $klaim = Confirmasi::where('id', $k->id)
        ->where('confirmation','no')
        ->where(function($q){ $q->whereNull('foto')->orWhere('foto',''); })
        ->update(['confirmation' => 'cancel', 'confirmationBy' => 'expired']);
      if (!$klaim) {
        continue;
      }
      $fresh = Confirmasi::find($k->id);
      $adopsi = Dataadopsi::where('invoice',$fresh->invoice)->get();
      foreach ($adopsi as $a) {
        Fototaging::where('idadopsi',$a->id)->delete();
        Pembayarantagging::where('idadopsi',$a->id)->delete();
        $pohon = Pohon::where('idpohon',$a->idpohon)->first();
        if ($pohon) {
          $pohon->adopted = 'available';
          $pohon->pengasuh = null;
          $pohon->nama = '';
          $pohon->invoice = null;
          $pohon->tgl_adopt = null;
          // Invoice mitra — lepas tautan ke mitra agar pohon kembali ke pool umum
          if ((string)$fresh->methode === 'Mitra') {
            $pohon->mitra_id = null;
            $pohon->reserved_name = null;
            $pohon->reserved_at = null;
            $pohon->reserved_admin = 0;
          }
          $pohon->update();
        }
      }
      Dataadopsi::where('invoice',$fresh->invoice)->delete();

      $isMitra = (string)$fresh->methode === 'Mitra';
      $link = $isMitra ? '/mitra/tagihan' : '/dashboard';
      $recipient = null;
      if ($isMitra) {
        $recipient = Member::where('emaile', (string)$fresh->email)->first();
      } else {
        $recipient = $fresh->idpengasuh ? Member::find($fresh->idpengasuh) : null;
      }
      if ($recipient) {
        $pesan = new Pesan();
        $pesan->idmember = $recipient->id;
        $pesan->pesan = 'Maaf, order Anda dibatalkan karena melewati batas waktu pembayaran 1x24 jam. Pohon telah dikembalikan ke daftar adopsi.';
        $pesan->pesan_en = 'Sorry, your order was canceled because it passed the 1x24 hour payment deadline. The tree has been returned to the adoption list.';
        $pesan->link = $link;
        $pesan->status = 'noread';
        $pesan->save();
        $this->kirimPush($recipient->id, 'Order Dibatalkan', 'Maaf, order Anda melewati batas waktu pembayaran 1x24 jam dan dibatalkan');
      }
    }
  }


  // Membatalkan verifikasi pembayaran: order dibatalkan, semua pohon pada
  // invoice dikembalikan ke "available" agar bisa diadopsi user lain, dan
  // data adopsi + foto taging terkait dihapus.
  public function batalverivication(Request $request){
       $data=Confirmasi::find($request->id);
       if(!$data){
                  return response()->json(
                        [
                          'message'=> "Confirmation Not Found",
                          'code'=>404
                        ]
                     );
       }
       $data->confirmation="cancel";
       $data->confirmationBy=$request->iduser;
       $data->update();

       $adopsi=Dataadopsi::where('invoice',$data->invoice)->get();
       foreach ($adopsi as $a) {
                  Fototaging::where('idadopsi',$a->id)->delete();
                  Pembayarantagging::where('idadopsi',$a->id)->delete();
                  $pohon=Pohon::where('idpohon',$a->idpohon)->first();
                  if($pohon){
                            $pohon->adopted="available";
                            // bersihkan jejak adopsi batal agar pohon betul-betul
                            // "bersih" untuk diadopsi donor lain (pola hapusadopsi)
                            $pohon->pengasuh=null;
                            $pohon->nama='';
                            $pohon->invoice=null;
                            $pohon->tgl_adopt=null;
                            $pohon->update();
                  }
       }
       Dataadopsi::where('invoice',$data->invoice)->delete();

                 //memberikan informasi bila order dibatalkan
                 $pesan=new Pesan();
       $pesan->idmember=$data->idpengasuh;
       $pesan->pesan="Maaf, order Anda telah dibatalkan";
       $pesan->pesan_en="Sorry, your order has been canceled";
       $pesan->link='/dashboard';
       $pesan->status="noread";
       $pesan->save();
       $this->kirimPush($data->idpengasuh, 'Order Dibatalkan', 'Maaf, order Anda telah dibatalkan');

                  return response()->json(
                        [
                          'message'=> "Succes Cancel Verivication",
                          'code'=>200
                        ]
                     );
  }


  // ===================== Mayar payment gateway =====================
  // Buat invoice Mayar untuk sebuah confirmation (jalur "Bayar Online").
  // Idempoten: bila invoice sudah pernah dibuat, balas link lama —
  // sekaligus menangkal 429 duplicate-request Mayar (jendela 1 menit).
  public function createinvoice(Request $request){
    $apikey = trim((string)env('MAYAR_API_KEY'));
    if ($apikey === '') {
      return response()->json([
        'code' => 500,
        'message' => 'MAYAR_API_KEY belum dikonfigurasi di server',
      ]);
    }
    $this->kedaluwarsaPembayaran();

    $conf = null;
    if ($request->filled('id')) {
      $conf = Confirmasi::find($request->id);
    } elseif ($request->filled('idmember')) {
      $conf = Confirmasi::where('idpengasuh', $request->idmember)->orderByDesc('id')->first();
    }
    if (!$conf) {
      return response()->json([
        'code' => 404,
        'message' => 'Confirmation Not Found',
      ]);
    }

    if ($conf->confirmation === 'cancel') {
      return response()->json([
        'code' => 409,
        'message' => 'Order sudah dibatalkan (batas pembayaran 1x24 jam terlewati)',
      ]);
    }

    if ($conf->link_invoice) {
      return response()->json([
        'code' => 200,
        'id' => $conf->id,
        'link' => $conf->link_invoice,
        'idinvoice' => $conf->idinvoice_mayar,
        'message' => 'Invoice sudah pernah dibuat',
      ]);
    }

    // Item invoice dari pohon pada order: rate = harga per tahun, quantity = durasi (year).
    $rows = Dataadopsi::where('invoice', $conf->invoice)->get();
    if (count($rows) === 0) {
      return response()->json([
        'code' => 404,
        'message' => 'Order untuk invoice ini kosong',
      ]);
    }

    $items = [];
    $subtotal = 0;
    foreach ($rows as $r) {
      $pohon = Pohon::where('idpohon', $r->idpohon)->first();
      $dur = max(1, (int)$r->dur);
      $rate = (int)round(((int)$r->price) / $dur);
      $items[] = [
        'quantity' => $dur,
        'rate' => $rate,
        'description' => 'Adopsi pohon ' . ($pohon ? $pohon->localname : $r->idpohon) . ' (' . $r->idpohon . ')',
      ];
      $subtotal += $rate * $dur;
    }
    // confirmation.price dapat memuat kode unik transfer → item penyesuaian.
    $selisih = ((int)$conf->price) - $subtotal;
    if ($selisih > 0) {
      $items[] = [
        'quantity' => 1,
        'rate' => $selisih,
        'description' => 'Kode unik transfer',
      ];
    }

    $member = Member::find($conf->idpengasuh);

    $ttl = max(1, (int)env('MAYAR_INVOICE_TTL_HOURS', 24));
    $expiredAt = gmdate('Y-m-d\TH:i:s\Z', time() + $ttl * 3600);

    try {
      $resp = Http::withToken($apikey)
        ->timeout(30)
        ->post(rtrim((string)env('MAYAR_BASE_URL', 'https://api.mayar.id/hl/v2'), '/') . '/invoices/create', [
          'name' => $conf->name,
          'email' => $conf->email,
          'mobile' => $this->mayarMobile($member ? $member->hp : null),
          'description' => 'Pohon Asuh - invoice ' . $conf->invoice,
          'expiredAt' => $expiredAt,
          'items' => $items,
          'extraData' => [
            // Mayar mensyaratkan nilai extraData berupa string
            'idconfirmation' => (string)$conf->id,
            'invoice' => (string)$conf->invoice,
          ],
        ]);
    } catch (\Throwable $e) {
      Log::error('createinvoice: gagal terhubung ke Mayar', ['error' => $e->getMessage()]);
      return response()->json([
        'code' => 502,
        'message' => 'Gagal terhubung ke Mayar: ' . $e->getMessage(),
      ]);
    }

    if (!$resp->successful()) {
      Log::error('createinvoice: Mayar menolak request', [
        'status' => $resp->status(),
        'body' => $resp->body(),
      ]);
      return response()->json([
        'code' => $resp->status(),
        'message' => 'Mayar menolak pembuatan invoice',
        'detail' => $resp->json(),
      ]);
    }

    $data = $resp->json('data');
    $link = $data['link'] ?? null;
    if (!$link) {
      Log::error('createinvoice: respons Mayar tanpa link', ['body' => $resp->body()]);
      return response()->json([
        'code' => 502,
        'message' => 'Respons Mayar tidak memuat link invoice',
      ]);
    }

    $conf->idinvoice_mayar = $data['id'] ?? null;
    $conf->link_invoice = $link;
    $conf->update();

    return response()->json([
      'code' => 200,
      'id' => $conf->id,
      'link' => $link,
      'idinvoice' => $conf->idinvoice_mayar,
      'message' => 'Invoice created',
    ]);
  }

  // Webhook Mayar. payment.received = pembayaran LUNAS → verifikasi
  // otomatis confirmation (paritas perilaku verivication manual).
  public function webhookmayar(Request $request){
    $payload = $request->all();
    Log::info('webhook mayar', $payload);

    $event = $payload['event'] ?? '';
    if ($event !== 'payment.received') {
      return response()->json(['ok' => true, 'ignored' => $event]);
    }

    $d = $payload['data'] ?? [];
    if (!is_array($d)) {
      return response()->json(['ok' => false, 'message' => 'payload tidak valid']);
    }

    // extraData dapat hadir sebagai objek, string JSON, atau lewat custom_field.
    $extra = $d['extraData'] ?? null;
    if (is_string($extra)) {
      $extra = json_decode($extra, true);
    }
    if (!is_array($extra)) {
      $cf = $d['custom_field'] ?? null;
      if (is_string($cf)) {
        $cf = json_decode($cf, true);
      }
      $extra = is_array($cf) ? $cf : [];
    }

    // DP online: verifikasi otomatis pembayaran DP. Sengaja dikembalikan lebih
    // awal — TIDAK menyentuh confirmation/data_adopsi/certnum (sertifikat
    // hanya terbit setelah pelunasan terverifikasi admin).
    $idPembayaran = !empty($extra['idpembayaran']) ? (int)$extra['idpembayaran'] : 0;
    $dpRow = null;
    if ($idPembayaran > 0) {
      $dpRow = DB::table('pembayaran')->where('id', $idPembayaran)->where('jenis', 'DP')->first();
    }
    if (!$dpRow && !empty($d['id'])) {
      $dpRow = DB::table('pembayaran')->where('idinvoice_mayar', $d['id'])->where('jenis', 'DP')->first();
    }
    if ($dpRow) {
      if ($dpRow->status !== 'menunggu') {
        return response()->json(['ok'=>true,'dp'=>$dpRow->id,'status'=>$dpRow->status,'already'=>true]);
      }
      DB::table('pembayaran')->where('id', $dpRow->id)->update([
        'status'=>'disetujui',
        'payment_ref'=>($d['id'] ?? $dpRow->payment_ref),
        'verified_at'=>now(),
        'updated_at'=>now(),
      ]);
      return response()->json(['ok'=>true,'dp'=>$dpRow->id,'status'=>'disetujui']);
    }

    $conf = null;
    if (!empty($extra['idconfirmation'])) {
      $conf = Confirmasi::find($extra['idconfirmation']);
    }
    if (!$conf && !empty($d['id'])) {
      $conf = Confirmasi::where('idinvoice_mayar', $d['id'])->first();
    }
    if (!$conf && !empty($d['amount']) && !empty($d['customerEmail'])) {
      $conf = Confirmasi::where('price', (int)$d['amount'])
        ->where('email', $d['customerEmail'])
        ->orderByDesc('id')
        ->first();
    }
    if (!$conf) {
      Log::warning('webhook mayar: confirmation tidak ditemukan', $payload);
      return response()->json(['ok' => false, 'message' => 'confirmation tidak ditemukan']);
    }

    if ($conf->confirmation === 'yes') {
      return response()->json(['ok' => true, 'message' => 'sudah diverifikasi', 'id' => $conf->id]);
    }

    // order sudah kadaluarsa batas pembayaran 1x24 jam → jangan verifikasi.
    // Uang tetap masuk ke Mayar utk order mati: beri tahu donor + admin agar
    // pengembalian dana ditangani (sebelumnya hanya tercatat di log).
    if ($conf->confirmation === 'cancel') {
      Log::warning('webhook mayar: pembayaran datang utk order cancel', ['id' => $conf->id, 'invoice' => $conf->invoice]);

      $pesan = new Pesan();
      $pesan->idmember = $conf->idpengasuh;
      $pesan->pesan = 'Pembayaran Anda untuk order '.$conf->invoice.' kami terima, tetapi order tersebut sudah dibatalkan. Tim kami akan menghubungi Anda mengenai pengembalian dana.';
      $pesan->pesan_en = 'We received your payment for order '.$conf->invoice.', but that order has been cancelled. Our team will contact you about a refund.';
      $pesan->link = '/dashboard';
      $pesan->status = "noread";
      $pesan->save();
      $this->kirimPush($conf->idpengasuh, 'Pembayaran Order Dibatalkan', 'Pembayaran diterima untuk order yang sudah dibatalkan');

      foreach (Member::where('admin',1)->get() as $k) {
        $isip = 'Dana Mayar masuk untuk order yang sudah DIBATALKAN: '.$conf->invoice.' (Rp'.number_format((int)$conf->price).'). Mohon cek Mayar dan proses pengembalian dana.';
        $isipen = 'Mayar payment received for a CANCELLED order: '.$conf->invoice.' (Rp'.number_format((int)$conf->price).'). Please check Mayar and refund the payment.';
        $pesan = new Pesan();
        $pesan->idmember = $k->id;
        $pesan->pesan = $isip;
        $pesan->pesan_en = $isipen;
        $pesan->link = '/admin/verifikasi/'.$conf->id;
        $pesan->status = "noread";
        $pesan->save();
        $this->kirimPush($k->id, 'Dana Order Batal Masuk', $isip);
      }

      return response()->json(['ok' => true, 'message' => 'order sudah dibatalkan', 'id' => $conf->id]);
    }

    $conf->confirmation = 'yes';
    $conf->confirmationBy = 'mayar';
    $conf->update();

    // informasi ke customer — pola verivication()
    $pesan = new Pesan();
    $pesan->idmember = $conf->idpengasuh;
    $pesan->pesan = 'Selamat, pembayaran Anda telah diverifikasi';
    $pesan->pesan_en = 'Congratulations, your payment has been verified';
    $pesan->link = '/dashboard';
    $pesan->status = 'noread';
    $pesan->save();
    $this->kirimPush($conf->idpengasuh, 'Pembayaran Terverifikasi', 'Selamat, pembayaran Anda telah diverifikasi');

    // terbitkan nomor sertifikat (paritas verivication manual)
    $this->isiCertnum($conf->invoice);

    return response()->json([
      'ok' => true,
      'code' => 200,
      'id' => $conf->id,
      'message' => 'Verifikasi otomatis berhasil',
    ]);
  }

  // Normalisasi no HP untuk Mayar: buang spasi/tanda, +62/62 → 08…
  // Kosong ATAU hasil buang-tanda tak sampai 10 digit (Mayar wajib ≥10,
  // mis. hp berisi "usercoba") → nomor default .env.
  private function mayarMobile($hp){
    $b = preg_replace('/[^0-9+]/', '', trim((string)$hp));
    if ($b === '') {
      $b = (string)env('MAYAR_DEFAULT_MOBILE', '085709947075');
    }
    if (str_starts_with($b, '+62')) {
      $b = '0' . substr($b, 3);
    } elseif (str_starts_with($b, '62') && strlen($b) > 10) {
      $b = '0' . substr($b, 2);
    }
    if (strlen($b) < 10) {
      return (string)env('MAYAR_DEFAULT_MOBILE', '085709947075');
    }
    return $b;
  }


public function getconfirmasi(Request $request){
      $this->kedaluwarsaPembayaran();
      // Backfill lazy: order terverifikasi ('yes') yang sertifikatnya gagal
      // terbit saat verifikasi (error 1406 era prefix ganda) diterbitkan
      // ulang di sini — donatur cukup membuka dashboard.
      $kosong = Dataadopsi::whereIn('invoice', function ($q) {
          $q->select('invoice')->from('confirmation')->where('confirmation', 'yes');
        })
        ->where(function ($q) {
          $q->whereNull('certnum')->orWhere('certnum', '');
        })
        ->distinct()->pluck('invoice');
    foreach ($kosong as $inv) {
      $this->isiCertnum($inv);
    }

      $data=Confirmasi::where('idpengasuh',$request->idmember)
      ->orderByDesc('id')
       ->get();
   
        if(count($data)>0){
                 $items = array();
                 foreach ($data as $k) {
                 $b['id'] = $k->id;
                 $b['invoice'] = $k->invoice;
                 $b['price'] = $k->price;
                 $b['tanggal'] = $k->tanggal;
                 $b['jml_pohon'] = $k->jml_pohon;
                 $b['confirmation'] = $k->confirmation;
                 $b['methode'] = $k->methode;
                 $b['created_at'] = $k->created_at;
                 $b['foto'] = !empty($k->foto)
                     ? $request->getSchemeAndHttpHost().str_replace('/index.php', '', $request->getBaseUrl()).'/upload/slider/'.$k->foto
                     : null;
                 $b['link_invoice'] = $k->link_invoice;
                 
                 array_push($items, $b);
        }
        return response()->json($items);
        }else {
            $items = array();
            array_push($items);
            return response()->json($items);
        }
  }
  
  
  
  public function uploadbuktitransfer(Request $request){
       if ($request->hasFile('image')) {
                 $file = $request->file('image');
                 $name_file = time().'.'.$file->getClientOriginalExtension();
                 $extension = $file->getClientOriginalExtension();
                 $ukuran_file = $file->getSize();
                 $destinationPath = base_path('public/upload/slider');
                 if (!file_exists($destinationPath)) {
                     mkdir($destinationPath, 0775, true);
                 }
                 $file->move($destinationPath,$name_file);
                 $data=Confirmasi::find($request->id);
                 $data->foto=       $name_file;
                 $data->update();
                     return response()->json(
                        [
                          'message'=> "Succes Upload",
                          'code'=>200 
                        ]
                     );
                 
       }
       
       
       
  }


public function confirmasipembayaran(Request $request){
    $this->bukaBekuKedaluwarsa();

    
    //menambahkan kedatabase konfirmasi pembayaran;
    if ($request->hasFile('image')) {
                 $file = $request->file('image');
                 $name_file = time().'.'.$file->getClientOriginalExtension();
                 $extension = $file->getClientOriginalExtension();
                 $ukuran_file = $file->getSize();
                 $destinationPath = 'public/upload/slider';
                 $file->move($destinationPath,$name_file);
                  // Tolak order bila ada pohon yang tidak lagi bisa diadopsi
                  // (dibekukan / dipesan admin / sudah diambil orang lain).
                  $basketCek = Tobasket::where('id_member', $request->input('id_member'))->get();
                  foreach ($basketCek as $bc) {
                    $pohonCek = Pohon::where('idpohon', $bc->id_pohon)->first();
                    if (!$this->pohonBisaDiadopsi($pohonCek)) {
                      $namaCek = $pohonCek ? $pohonCek->localname : $bc->id_pohon;
                      return response()->json([
                        'value' => '409',
                        'pesan' => "Pohon {$namaCek} ({$bc->id_pohon}) sudah tidak tersedia untuk diadopsi.",
                      ], 409);
                    }
                  }

                  //membuat nomer invoce otomatis
                    $tanggalpesan=Date('Y-m-d');
                    $nomerinvoice=$this->buatInvoiceAcak();
                    
                    
                    $data=new Confirmasi();
                    $data->invoice=$nomerinvoice;
                    $data->tgl_pesan=$tanggalpesan;
                    $data->idpengasuh=$request->input('id_member');
                    $data->name=$request->input('name');
                    $data->email=$request->input('email');
                    $data->methode=$request->input('methode');
                    $data->cur="IDR";
                    $data->price=$request->input('price');
                    $data->tanggal=$tanggalpesan;
                    $data->jml_pohon=$request->input('jml_pohon');
                    $data->confirmation="no";
                    $data->foto=$name_file;
                    $data->save();
                    $idconfirmation=$data->id;
                  //mencari detail pohon yang di beli oleh member;
        $bd=Tobasket::where('id_member',$request->id_member)->get();
        if(count($bd)>0){
        
         foreach ($bd as $k) {
            $caridatapohon=Pohon::where('idpohon',$k->id_pohon)->first();
            $carihargaperpohon=Tobasket::where([['id_pohon',$k->id_pohon],['id_member',$request->input('id_member')]])->first();
            //update status pohon 
               
    $caridatapohon->adopted="reserved";
    $caridatapohon->update();
    
            //
            $t=$carihargaperpohon->y;
              //data untuk menyimpan ke data adopsi
            
            $idpohon=$k->id_pohon;
            $desa=$caridatapohon->desa;
            $pengasuh=$request->input('id_member');
            // nama penerima (data_adopsi.nama — tercetak di sertifikat):
            // pakai nama penerima hadiah dari basket bila diisi, selain itu
            // nama pemesan.
            $nama=trim((string)($k->nama ?? ''));
            // basket.nama terisi = adopsi hadiah → tandai gfrom utk deteksi
            // UI (pohon sendiri juga bernama lengkap sejak checkout baru).
            $hadiah=$nama!=='' ? 1 : 0;
            if($nama===''){ $nama=$request->input('name'); }
            $price=$carihargaperpohon->subtotal;
            $cur="IDR";
            $methode=$request->input('methode');
            $tgl_adopt=$carihargaperpohon->tanggal;
            $certnum="";
            $dur=$carihargaperpohon->y;
            $memo=$carihargaperpohon->pesan ?? '';
            $admin=0;
            $proses=1;
            $invoice=$nomerinvoice;
            $tgl_exp = date('Y-m-d', strtotime(''.+$t.' year',  strtotime($carihargaperpohon->tanggal)));
           
            
                   
            $data=new Dataadopsi();
            $data->idpohon=$idpohon;
            $data->desa=$desa;
            $data->pengasuh=$pengasuh;
            $data->nama=$nama;
            $data->price=$carihargaperpohon->subtotal;
            $data->cur="IDR";
            $data->methode="Transfer";
            $data->tgl_adopt=$tgl_adopt;
            $data->gfrom=$hadiah;
            $data->certnum="";
            $data->memo=$memo;
            $data->admin=0;
            $data->proses=1;
            $data->invoice=$invoice;
            $data->dur=$carihargaperpohon->y;
            $data->tgl_exp=$tgl_exp;
            $data->save(); 
            
         }
         $hapuskeranjang=Tobasket::where('id_member',$request->id_member);
         if($hapuskeranjang){
             $hapuskeranjang->delete();
         }else{

         }

         // beri tahu admin soal order baru (pesan in-app + push FCM)
         $this->notifikasiCheckoutAdmin($request->input('id_member'), $idconfirmation);
      
          return response()->json(
            [
              'message'=> "Succes Add",
              'code'=>200,
              'id'=> $idconfirmation,
              'invoice'=> $nomerinvoice
            ]
       );
                 
                 
    }
    
    //akhhir 
    
    
    
    
    
    
    
    
    
    
    
   
         
    }else{ //membuat nomer invoce otomatis
                    // Tolak seluruh order bila ada pohon yang tidak lagi bisa
                    // diadopsi (dibekukan / dipesan admin / sudah diambil).
                    $basketCek = Tobasket::where('id_member', $request->input('id_member'))->get();
                    foreach ($basketCek as $bc) {
                      $pohonCek = Pohon::where('idpohon', $bc->id_pohon)->first();
                      if (!$this->pohonBisaDiadopsi($pohonCek)) {
                        $namaCek = $pohonCek ? $pohonCek->localname : $bc->id_pohon;
                        return response()->json([
                          'value' => '409',
                          'pesan' => "Pohon {$namaCek} ({$bc->id_pohon}) sudah tidak tersedia untuk diadopsi.",
                        ], 409);
                      }
                    }

                    $tanggalpesan=Date('Y-m-d');
                    $nomerinvoice=$this->buatInvoiceAcak();
                    
                    
                    $data=new Confirmasi();
                    $data->invoice=$nomerinvoice;
                    $data->tgl_pesan=$tanggalpesan;
                    $data->idpengasuh=$request->input('id_member');
                    $data->name=$request->input('name');
                    $data->email=$request->input('email');
                    $data->methode=$request->input('methode');
                    $data->cur="IDR";
                    $data->price=$request->input('price');
                    $data->tanggal=$tanggalpesan;
                    $data->jml_pohon=$request->input('jml_pohon');
                    $data->confirmation="no";

                    $data->save();
                    $idconfirmation=$data->id;
                  //mencari detail pohon yang di beli oleh member;
    $bd=Tobasket::where('id_member',$request->id_member)->get();
    if(count($bd)>0){
        
         foreach ($bd as $k) {
            $caridatapohon=Pohon::where('idpohon',$k->id_pohon)->first();
            $carihargaperpohon=Tobasket::where([['id_pohon',$k->id_pohon],['id_member',$request->input('id_member')]])->first();
                         
            $caridatapohon->adopted="reserved";
            $caridatapohon->update();
            $t=$carihargaperpohon->y;
              //data untuk menyimpan ke data adopsi
            
            $idpohon=$k->id_pohon;
            $desa=$caridatapohon->desa;
            $pengasuh=$request->input('id_member');
            // nama penerima (data_adopsi.nama — tercetak di sertifikat):
            // pakai nama penerima hadiah dari basket bila diisi, selain itu
            // nama pemesan.
            $nama=trim((string)($k->nama ?? ''));
            // basket.nama terisi = adopsi hadiah → tandai gfrom utk deteksi
            // UI (pohon sendiri juga bernama lengkap sejak checkout baru).
            $hadiah=$nama!=='' ? 1 : 0;
            if($nama===''){ $nama=$request->input('name'); }
            $price=$carihargaperpohon->subtotal;
            $cur="IDR";
            $methode=$request->input('methode');
            $tgl_adopt=$carihargaperpohon->tanggal;
            $certnum="";
            $dur=$carihargaperpohon->y;
            $memo=$carihargaperpohon->pesan ?? '';
            $admin=0;
            $proses=1;
            $invoice=$nomerinvoice;
            $tgl_exp = date('Y-m-d', strtotime(''.+$t.' year',  strtotime($carihargaperpohon->tanggal)));
           
            
                   
            $data=new Dataadopsi();
            $data->idpohon=$idpohon;
            $data->desa=$desa;
            $data->pengasuh=$pengasuh;
            $data->nama=$nama;
            $data->price=$carihargaperpohon->subtotal;
            $data->cur="IDR";
            $data->methode="Transfer";
            $data->tgl_adopt=$tgl_adopt;
            $data->gfrom=$hadiah;
            $data->certnum="";
            $data->memo=$memo;
            $data->admin=0;
            $data->proses=1;
            $data->invoice=$invoice;
            $data->dur=$carihargaperpohon->y;
            $data->tgl_exp=$tgl_exp;
            $data->save(); 
            
         }
         $hapuskeranjang=Tobasket::where('id_member',$request->id_member);
         if($hapuskeranjang){
             $hapuskeranjang->delete();
         }else{

         }

         // beri tahu admin soal order baru (pesan in-app + push FCM)
         $this->notifikasiCheckoutAdmin($request->input('id_member'), $idconfirmation);
      
          return response()->json(
            [
              'message'=> "Succes Add",
              'code'=>200,
              'id'=> $idconfirmation,
              'invoice'=> $nomerinvoice
            ]
       );
                 
                 
    }
    }
    
    }
  
  
  public function mytrolleydelete(Request $request){
        $data=Tobasket::where('id',$request->id);
        if($data){
          $data->delete();
          return response()->json(
            [
              'message'=> 'Delete Success',
              'code'=>200 
            ]
            );
        }else{
          return response()->json(
            [
              'message'=> "Data dengan ID = $request->id Tidak Ditemukan",
              'code'=>404
            ]
            );
        }
      
  }
  
  
  public function mytrolleygrandtotal(Request $request){
    
         $cek=Tobasket::where('id_member',$request->idmember)->get();
      $jumlahtroli=0;
      if($cek){
          $data=Tobasket::where('id_member',$request->idmember)
            ->sum('subtotal');;
            $jumlahtroli=$data;  
        return response()->json([
                'value'=>'200',
                'jumlah' =>$jumlahtroli,
        ]);
      }else{
          return response()->json([
                'value'=>'205',
                'jumlah' =>0,
        ]);
      }
      
  }
  
  public function mytrolley(Request $request){
    
      
      
      $data=Tobasket::Join('data_pohon','data_basket.id_pohon','=','data_pohon.idpohon')
       ->where('data_basket.id_member',$request->idmember)
       ->get(['data_basket.*','data_pohon.localname','data_pohon.desa','data_pohon.foto_pohon','data_pohon.harga']);
   
        if(count($data)>0){
                 $items = array();
                 foreach ($data as $k) {
                 $b['id'] = $k->id;
                 $b['idpohon'] = $k->id_pohon;
                 $b['years'] = $k->y;
                 $b['pesan'] = $k->pesan;
                 $b['tanggal'] = $k->tanggal;
                 $b['localname'] = $k->localname;
                 $b['desa'] = $k->desa;
                 $b['foto_pohon'] = $k->foto_pohon;
                 $b['harga'] = $k->harga;
                 $b['subtotal'] = $k->subtotal;
                 
                 array_push($items, $b);
        }
        return response()->json($items);
        }else {
          $items = array();
            array_push($items);
            return response()->json($items);
            
             //return response()->json([]);
            
            
            
        }
      
  }
  
  
  
  
  public function gettroley(Request $request){
      $cek=Tobasket::where('id_member',$request->idmember)->get();
      $jumlahtroli=0;
      if($cek){
          $data=Tobasket::where('id_member',$request->idmember)->count();
            $jumlahtroli=$data;  
        return response()->json([
                'value'=>'200',
                'jumlah' =>$jumlahtroli,
        ]);
      }else{
          return response()->json([
                'value'=>'200',
                'jumlah' =>0,
        ]);
      }
      
  }
  
  public function pohonimage(Request $request){
      $data=Pohonimage::where('idpohon',$request->idpohon)->orderBy('id')->get();
      if(count($data)>0){
    $items = array();
    foreach ($data as $k) {
      // id disertakan agar admin web bisa hapus foto (hapuspohonimage).
      $b['id'] = $k->id;
      $b['urlnya'] = $k->urlnya;

      array_push($items, $b);
    }
    return response()->json($items);
  }else {
    $items = array();
    array_push($items);
    return response()->json($items);
  }
  }

  // Tambah foto galeri pohon (multipart): file disimpan di server, baris
  // imagepohon diisi URL self-hosted.
  public function uploadimage(Request $request){
    $idpohon = trim((string)$request->input('idpohon'));
    if ($idpohon === '') {
      return response()->json(['value' => '400', 'pesan' => 'idpohon wajib diisi'], 400);
    }
    if (!Pohon::where('idpohon', $idpohon)->exists()) {
      return response()->json(['value' => '404', 'pesan' => 'Pohon tidak ditemukan'], 404);
    }
    if (!$request->hasFile('image')) {
      return response()->json(['value' => '400', 'pesan' => 'No file uploaded'], 400);
    }

    $file=$request->file('image');
    $ext=strtolower($file->getClientOriginalExtension());
    if (!in_array($ext, ['jpg','jpeg','png','webp'])) {
      return response()->json(['value' => '400', 'pesan' => 'Ekstensi harus jpg/jpeg/png/webp'], 400);
    }
    if ($file->getSize() > 2 * 1024 * 1024) {
      return response()->json(['value' => '400', 'pesan' => 'Ukuran maksimal 2MB'], 400);
    }

    $name_file='pohon_'.time().'_'.strtoupper(substr(md5(uniqid(rand(), true)), 0, 6)).'.'.$ext;
    $destinationPath=base_path('public/upload/pohon');
    if (!file_exists($destinationPath)) {
      mkdir($destinationPath, 0775, true);
    }
    $file->move($destinationPath, $name_file);

    $url=$request->getSchemeAndHttpHost().str_replace('/index.php', '', $request->getBaseUrl()).'/upload/pohon/'.$name_file;

    $data=new Pohonimage();
    $data->idpohon=$idpohon;
    $data->urlnya=$url;
    $data->save();

    return response()->json([
        'value'=>'200',
        'pesan'=>'Success',
        'url'=>$url,
        'id'=>$data->id,
    ]);
  }

  // Hapus satu foto galeri pohon by id baris imagepohon.
  public function hapuspohonimage(Request $request){
    $row=Pohonimage::find($request->id);
    if (!$row) {
      return response()->json(['value' => '404', 'pesan' => 'Foto tidak ditemukan'], 404);
    }
    $row->delete();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }


  public function updateforcertificate(Request $request){
    $id=$request->id;
    //$idpohon=$request->idpohon;



    $data=Dataadopsi::find($id);
    $iduser=$data->pengasuh;
    $linkSertifikat = $data->certnum
        ? '/sertifikat/' . str_replace('%2F', '/', rawurlencode($data->certnum))
        : '/dashboard';

    $data->proses=0;
    $data->update();

     $data=new Pesan();
        $data->idmember=$iduser;
        $data->pesan="Selamat Pohon anda telah selesai di taging certificat anda dapat di download";
        $data->pesan_en="Congratulations, your tree has been tagged and your certificate is ready to download";
        $data->link=$linkSertifikat;
        $data->status="noread";
        $data->save();

    $this->kirimPush($iduser, 'Certificat Received',
        'Selamat Pohon anda telah selesai di taging certificat anda dapat di download');




  }





  public function updatestatuscomplate(Request $request){

    $id=$request->id;
    $idpohon=$request->idpohon;

    if($r = $this->guardAccTagging($id)) return $r;

      $data=Dataadopsi::find($id);
    $statuspohon=Pohon::where('idpohon',$idpohon)->first();
    
        $data1=new Pesan();
        $data1->idmember=$data->pengasuh;
        $data1->pesan="Pohon anda telah selesai tagging";
        $data1->pesan_en="Your tree has been tagged";
        $data1->link=$data->certnum
            ? '/sertifikat/' . str_replace('%2F', '/', rawurlencode($data->certnum))
            : '/dashboard';
        $data1->status="noread";
        $data1->save();
        $this->kirimPush($data->pengasuh, 'Tagging Selesai', 'Pohon anda telah selesai tagging');

        // Email ke pengadopsi saat tagging pohon selesai.
        try {
          $penerima = Member::find($data->pengasuh);
          if ($penerima && !empty($penerima->emaile) && filter_var($penerima->emaile, FILTER_VALIDATE_EMAIL)) {
            $linkTagging = rtrim((string)env('WEB_URL', 'https://pohonasuh.io'), '/') . $data1->link;
            $html = $this->templateEmail(
              'Tagging Pohon Selesai',
              'Halo '.htmlspecialchars((string)$penerima->name, ENT_QUOTES, 'UTF-8').', tagging untuk pohon dengan kode '.htmlspecialchars((string)$idpohon, ENT_QUOTES, 'UTF-8').' sudah selesai. Sertifikat Anda dapat dilihat dan diunduh melalui tombol berikut.',
              'Lihat Sertifikat',
              $linkTagging,
              'Jika Anda tidak merasa melakukan adopsi, abaikan email ini.'
            );
            $this->kirimEmailResend($penerima->emaile, 'Tagging Pohon Selesai — Pohon Asuh', $html);
          }
        } catch (\Throwable $e) {
          Log::error('email tagging selesai gagal: '.$e->getMessage());
        }
    
    
  
    
    
    $statuspohon=Pohon::where('idpohon',$idpohon)->first();
    $statuspohon->adopted="adopted";
    $statuspohon->update();
    $data->proses=3;
    $data->update();

    // beri tahu semua admin: tagging pohon selesai (push FCM via kirimPush —
    // API legacy HTTP FCM sudah dimatikan Google)
    $caripohon=Pohon::where('idpohon',$request->idpohon)->first();
    $namapohon=$caripohon->localname;
    $namadesa=$caripohon->desa;
    foreach (Member::where('admin',1)->get() as $k) {
        $this->kirimPush($k->id, 'Tagging Complate',
            "Kode {$idpohon}, Nama Pohon: {$namapohon}, di desa {$namadesa}, Tagging Complate");
    }








    return response()->json([ 
      'value' =>"200",
      'message'=>"Tagging Complate"
    ]);  
    
    

  }
  
  


  public function getdetailimage(Request $request){
   // Baris catatan-saja (urlnya null, lihat updatenoted) bukan foto —
   // disaring agar app lama tidak merender gambar kosong.
   $data=Detailimage::where('idorder',$request->idorder)
     ->whereNotNull('urlnya')
     ->where('urlnya','!=','')
     ->get();
   if(count($data)>0){
    $items = array();
    foreach ($data as $k) {
      $b['urlnya'] = $k->urlnya;
     
      array_push($items, $b);
    }
    return response()->json($items);
  }else {
    $items = array();
    array_push($items);
    return response()->json($items);
  }

  }

  public function ceklatlangpohon(Request $request){
    $data=Pohon::where('idpohon',$request->idpohon)->first();
    if($data){
      return response()->json([
        'value'=>'200',
        'id' =>$data->id,
        'latitude' =>$data->latitude,
        'longitude' =>$data->longitude,
        
         ]);
    }else{
      return response()->json([
        'value'=>'0',
        'id' =>"",
        'latitude' =>"",
        'longitude' =>"",
        ]);
    }
  }



  // Guard alur tagging baru: catatan/foto tagging + "Tandai Selesai" hanya
  // boleh setelah permintaan "Mulai Proses" di-acc admin (acctaging).
  // Return response 404/409 bila belum — null bila boleh lanjut.
  private function guardAccTagging($idadopsi){
    $data=Dataadopsi::find($idadopsi);
    if(!$data){
      return response()->json([
        'value' =>404,
        'pesan' =>"Data adopsi tidak ditemukan"
      ]);
    }
    if((int)$data->proses !== 2 || (int)$data->acc_tagging !== 1){
      return response()->json([
        'value' =>409,
        'pesan' =>(int)$data->proses === 3
          ? "Order sudah selesai — foto tagging terkunci"
          : "Order menunggu persetujuan admin"
      ]);
    }
    return null;
  }

  // "Mulai Proses" petugas (alur tagging baru): order masuk Di Proses sebagai
  // PERMINTAAN (acc_tagging=0) — admin dinotifikasi untuk acc. Notifikasi
  // donatur dipindah ke momen acc (acctaging) karena tagging belum benar2
  // dimulai sebelum disetujui.
  public function updatestatusproses(Request $request){

    $id=$request->id;
    $data=Dataadopsi::find($id);
    if(!$data){
      return response()->json([
        'value' =>404,
        'pesan' =>"Data adopsi tidak ditemukan"
      ]);
    }
    if((int)$data->proses !== 1){
      return response()->json([
        'value' =>409,
        'pesan' =>"Order tidak berstatus Baru"
      ]);
    }

    $data->proses=2;
    $data->acc_tagging=0;
    $data->acc_by=null;
    $data->update();

    foreach (Member::where('admin',1)->get() as $k) {
        $isip = "Permintaan proses tagging pohon {$data->idpohon} (invoice {$data->invoice}) dari desa {$data->desa} menunggu persetujuan";
        $isipen = "Tagging process request for tree {$data->idpohon} (invoice {$data->invoice}) from village {$data->desa} awaiting approval";
        $pesan = new Pesan();
        $pesan->idmember = $k->id;
        $pesan->pesan = $isip;
        $pesan->pesan_en = $isipen;
        $pesan->link = '/admin/tagging?proses=2';
        $pesan->status = "noread";
        $pesan->save();
        $this->kirimPush($k->id, 'Permintaan Tagging', $isip);
    }

    return response()->json([
      'value' =>"200",
      'pesan'=>"Permintaan proses tagging dikirim — menunggu persetujuan admin"
    ]);

  }

  // Batalkan PROSES tagging satu pohon (kebalikan updatestatusproses):
  // proses kembali ke 1 (Baru) + foto tagging siklus adopsi ini dihapus.
  // Order/adopsi TETAP ADA — khusus petugas yang salah memulai proses;
  // donatur TIDAK dinotifikasi (alur internal). Proses 3 (selesai) tak boleh.
  public function batalproses(Request $request){
    $data=Dataadopsi::find($request->id);
    if(!$data){
      return response()->json([
        'value' =>404,
        'pesan' =>"Data adopsi tidak ditemukan"
      ]);
    }
    if((int)$data->proses === 3){
      return response()->json([
        'value' =>409,
        'pesan' =>"Order sudah selesai ditandai dan tidak bisa dibatalkan prosesnya"
      ]);
    }
    Fototaging::where('idadopsi',$data->id)->delete();
    $data->proses=1;
    $data->acc_tagging=0;
    $data->acc_by=null;
    $data->update();
    return response()->json([
      'value' =>"200",
      'pesan' =>"Proses tagging dibatalkan, order kembali ke daftar Baru"
    ]);
  }

  // Acc/tolak PERMINTAAN "Mulai Proses" petugas (alur tagging baru).
  // acc   → form catatan + upload foto terbuka bagi petugas; donatur diberi
  //         tahu tagging dimulai; petugas desa diberi tahu disetujui.
  // tolak → order kembali ke daftar Baru (petugas bisa mengajukan ulang).
  public function acctaging(Request $request){
    $data=Dataadopsi::find($request->id);
    if(!$data){
      return response()->json([
        'value' =>404,
        'pesan' =>"Data adopsi tidak ditemukan"
      ]);
    }
    if((int)$data->proses !== 2 || (int)$data->acc_tagging !== 0){
      return response()->json([
        'value' =>409,
        'pesan' =>"Tidak ada permintaan tagging yang menunggu persetujuan untuk order ini"
      ]);
    }

    // Pesan ke semua petugas desa order ini (pola sendNotifkepengurus).
    $desa=Desa::where('nama',$data->desa)->first();
    $petugas=$desa ? DesaPetugas::where('iddesa',$desa->id)->get() : collect();

    if($request->aksi === 'acc'){
      $data->acc_tagging=1;
      $data->acc_by=$request->oleh;
      $data->update();

      $data1=new Pesan();
      $data1->idmember=$data->pengasuh;
      $data1->pesan="Pohon Anda Sedang Dalam Proses Taging";
      $data1->pesan_en="Your tree is in the tagging process";
      $data1->link='/pohon/' . rawurlencode($data->idpohon);
      $data1->status="noread";
      $data1->save();
      $this->kirimPush($data->pengasuh, 'Proses Taging', 'Pohon Anda Sedang Dalam Proses Taging');

      foreach ($petugas as $p) {
        $isip="Permintaan tagging pohon {$data->idpohon} DISETUJUI admin — silakan unggah foto tagging dan tandai selesai";
        $isipen="Tagging request for tree {$data->idpohon} APPROVED by admin — please upload the tagging photos and mark it complete";
        $pesan=new Pesan();
        $pesan->idmember=$p->idpetugas;
        $pesan->pesan=$isip;
        $pesan->pesan_en=$isipen;
        $pesan->link='/admin/tagging?proses=2';
        $pesan->status="noread";
        $pesan->save();
        $this->kirimPush($p->idpetugas, 'Permintaan Tagging', $isip);
      }

      return response()->json([
        'value' =>"200",
        'pesan' =>"Permintaan tagging disetujui"
      ]);
    }

    Fototaging::where('idadopsi',$data->id)->delete();
    $data->proses=1;
    $data->acc_tagging=0;
    $data->acc_by=null;
    $data->update();

    foreach ($petugas as $p) {
      $isip="Permintaan tagging pohon {$data->idpohon} DITOLAK admin — order kembali ke daftar Baru";
      $isipen="Tagging request for tree {$data->idpohon} REJECTED by admin — order returned to the New list";
      $pesan=new Pesan();
      $pesan->idmember=$p->idpetugas;
      $pesan->pesan=$isip;
      $pesan->pesan_en=$isipen;
      $pesan->link='/admin/tagging?proses=1';
      $pesan->status="noread";
      $pesan->save();
      $this->kirimPush($p->idpetugas, 'Permintaan Tagging', $isip);
    }

    return response()->json([
      'value' =>"200",
      'pesan' =>"Permintaan tagging ditolak — order kembali ke daftar Baru"
    ]);
  }

  // Badge menu Order Tagging admin: jumlah permintaan menunggu acc.
  public function permintaantaggingcount(){
    $jumlah=Dataadopsi::where('proses',2)->where('acc_tagging',0)->count();
    return response()->json([
      'value' =>"200",
      'jumlah' =>$jumlah
    ]);
  }

  public function ordercustomer(Request $request){
     // idpohon tak unik di data_pohon → dedup MIN(id) agar join 1:1 (anti fan-out)
     $data = Dataadopsi::join(
            DB::raw('(SELECT idpohon, MIN(id) AS pmin_id FROM data_pohon GROUP BY idpohon) pmin'),
            'data_adopsi.idpohon', '=', 'pmin.idpohon')
        ->join('data_pohon', 'data_pohon.id', '=', 'pmin.pmin_id')
        ->whereIn('data_adopsi.proses', [1, 2, 3])
        ->selectRaw('
            data_adopsi.id,
            data_adopsi.idpohon,
            data_adopsi.pengasuh,
            data_adopsi.nama,
            data_adopsi.price,
            data_adopsi.cur,
            data_adopsi.methode,
            data_adopsi.tgl_adopt,
            data_adopsi.gfrom,
            data_adopsi.certnum,
            data_adopsi.dur,
            data_adopsi.memo,
            data_adopsi.admin,
            data_adopsi.proses,
            data_adopsi.acc_tagging,
            data_adopsi.invoice,
            data_pohon.localname,
            data_pohon.foto_pohon,
            data_pohon.latitude,
            data_pohon.longitude,
            data_pohon.diameter,
            data_pohon.tinggi,
            data_pohon.keliling,
            data_adopsi.created_at,
            data_adopsi.updated_at,
            data_adopsi.tgl_exp,
            data_adopsi.desa,
            data_adopsi.mitra_id,
            data_adopsi.program_id
        ')
        ->distinct() // Hindari duplikasi
        ->orderBy('data_adopsi.tgl_adopt', 'desc')
        ->orderBy('data_adopsi.id', 'desc')
        ->get();

    // Jika data ditemukan
    if ($data->count() > 0) {
        $items = [];

        foreach ($data as $k) {
            // Satu baris per pohon; order multi-pohon = beberapa baris invoice sama.
            // Duplikasi dengan distinct() di query sudah tercakup — jangan dedupe
            // per invoice di sini atau pohon lain dalam order yang sama hilang.

            // Ambil data konfirmasi (hanya satu baris)
            $cekconfirm = Confirmasi::where('invoice', $k->invoice)->first();
            $confirm = $cekconfirm ? $cekconfirm->confirmation : "";

            // Ambil nama yang melakukan konfirmasi
            $confirmBy = "";
            if ($cekconfirm) {
                $ambilnamaconfirmasi = Member::where('id', $cekconfirm->confirmationBy)->first();
                $confirmBy = $ambilnamaconfirmasi ? $ambilnamaconfirmasi->name : "";
            }

            // Ambil ID konfirmasi (hanya satu data)
            $idconfirmasi = $cekconfirm ? $cekconfirm->id : 0;

            // Ambil foto transaksi jika ada
            $fotopembayaran = $cekconfirm ? $cekconfirm->foto : "";

            // Format tanggal
            $created_at_formatted = $k->created_at ? $k->created_at->format('d-M-Y H:i:s') : "";

            // Simpan data ke dalam array
            $b = [
                'id' => $k->id,
                'idpohon' => $k->idpohon,
                'pengasuh' => $k->pengasuh,
                'nama' => $k->nama,
                'price' => $k->price,
                'cur' => $k->cur,
                'methode' => $k->methode,
                'tgl_adopt' => $k->tgl_adopt,
                'gfrom' => $k->gfrom,
                'certnum' => $k->certnum,
                'dur' => $k->dur,
                'memo' => $k->memo,
                'admin' => $k->admin,
                'proses' => $k->proses,
                'acc' => (int) $k->acc_tagging,
                'invoice' => $k->invoice,
                'confirmasi' => $confirm,
                'confirmasiBy' => $confirmBy,
                'confirmasiid' => $idconfirmasi,
                'localname' => $k->localname,
                'created_at' => $created_at_formatted,
                'foto_pohon' => $k->foto_pohon,
                'latitude' => $k->latitude,
                'longitude' => $k->longitude,
                'diameter' => $k->diameter,
                'tinggi' => $k->tinggi,
                'keliling' => $k->keliling,
                'tgl_exp' => $k->tgl_exp,
                'foto' => $fotopembayaran,
                'fotopembayaran' => !empty($fotopembayaran) ? $request->getSchemeAndHttpHost().str_replace('/index.php', '', $request->getBaseUrl()).'/upload/slider/'.$fotopembayaran  : "",
                'desa' => $k->desa,
                'mitra_id' => $k->mitra_id ? (int) $k->mitra_id : null,
                'program_id' => $k->program_id ? (int) $k->program_id : null,
                // Total dari tabel confirmation (sudah termasuk kode unik) dan
                // jumlah pohon per invoice — dipakai app utk mengelompokkan order.
                'total' => $cekconfirm ? $cekconfirm->price : $k->price,
                'jmlpohon' => $cekconfirm ? (int) $cekconfirm->jml_pohon : 1,
                // Tautan bayar online Mayar bila donor sudah membuat tagihan —
                // dipakai panel admin menandai order ber-tagihan-online pada
                // daftar "Menunggu Pembayaran".
                'link_invoice' => $cekconfirm ? $cekconfirm->link_invoice : null,
                // Waktu terakhir baris adopsi di-update (mis. petugas mengubah
                // proses taging) + jumlah foto taging pohon ini (konsisten
                // dgn lihatfototaging yang query per idpohon).
                'updated_at' => $k->updated_at ? $k->updated_at->format('d-M-Y H:i') : "",
                'jmlfoto' => Fototaging::where('idpohon', $k->idpohon)->count()
            ];

            array_push($items, $b);
        }

        return response()->json($items);
    } else {
        return response()->json([]);
    }

  }


    
  public function ordercustomerbypengurus(Request $request){
    
    // Semua desa yang diampu petugas (pivot desa_petugas, banyak-ke-banyak).
    $desaAmpu=DesaPetugas::where('idpetugas',$request->iduser)->pluck('iddesa');
    $namadesaList=Desa::whereIn('id',$desaAmpu)->pluck('nama');
    $namadesa=$namadesaList->first();
    $namadesa=$namadesa ? $namadesa : "";

    // Param `semua` (panel admin web): lewati pembatasan desa tugas agar
    // admin program melihat order tagging dari SEMUA desa. Aplikasi mobile
    // tidak mengirim parameter ini sehingga perilakunya tetap.
    $semuaDesa=$request->filled('semua');
    

    
    
    
    
    // idpohon tak unik di data_pohon → dedup MIN(id) agar join 1:1 (anti fan-out)
    $data=Dataadopsi::join(
        DB::raw('(SELECT idpohon, MIN(id) AS pmin_id FROM data_pohon GROUP BY idpohon) pmin'),
        'data_adopsi.idpohon','=','pmin.idpohon')
    ->join('data_pohon','data_pohon.id','=','pmin.pmin_id')
      ->whereIn('data_adopsi.proses',[1,2,3])
      ->when(!$semuaDesa, function($q) use ($namadesaList) {
          $q->whereIn('data_adopsi.desa',$namadesaList);
      })

      ->orderBy('data_adopsi.tgl_adopt','desc')
      ->orderBy('data_adopsi.id','desc')
    ->get(['data_adopsi.*','data_pohon.localname','data_pohon.foto_pohon','data_pohon.latitude','data_pohon.longitude','data_pohon.diameter','data_pohon.tinggi','data_pohon.keliling']);
    if(count($data)>0){
      // Peta desa (nama → row) untuk lokasi lengkap di papan taging — saat
      // `semua`, cakup desa yang benar-benar muncul di hasil (bisa di luar
      // penugasan petugas).
      $desaMap = Desa::whereIn('nama', $semuaDesa ? $data->pluck('desa')->unique() : $namadesaList)->get()->keyBy('nama');
      $items = array();
      foreach ($data as $k) {
        $desaRow = $desaMap->get($k->desa);
        $b['id'] = $k->id;
        $b['idpohon'] = $k->idpohon;
        $b['pengasuh']=$k->pengasuh;
        $b['nama']=$k->nama;
        $b['price']=$k->price;
        $b['cur']=$k->cur;
        $b['methode']=$k->methode;
        $b['tgl_adopt']=$k->tgl_adopt;
        $b['gfrom']=$k->gfrom;
        $b['certnum']=$k->certnum;
        $b['dur']=$k->dur;
        $b['memo']=$k->memo;
        $b['admin']=$k->admin;
        $b['proses']=$k->proses;
        $b['acc']=(int)$k->acc_tagging;
        $b['invoice']=$k->invoice;
       
       
       $cekconfirm=Confirmasi::where('invoice',$k->invoice)->first();
          if($cekconfirm){
        $confirm=$cekconfirm->confirmation;
        
        $ambilnamaconfirmasi=Member::where('id',$cekconfirm->confirmationBy)->first();
        if($ambilnamaconfirmasi){
        $namanya=$ambilnamaconfirmasi->name;    
        $b['confirmasiBy']=$namanya;  
        }else{
            $namanya="";
            $b['confirmasiBy']=$namanya;  
        }
        
        
        
        $confirmBy=$cekconfirm->confirmationBy;
        
        }else{
            $confirm="";    
        }
        
        $idconfirmasi=Confirmasi::where('invoice',$k->invoice)->first();
          if($idconfirmasi){
        $confirmid=$idconfirmasi->id;    
        }else{
            $confirmid=0;    
        }
              
        $b['confirmasi']=$confirm;
        $b['localname']=$k->localname;
        $b['created_at']=$k->created_at->format('d-M-Y h:m:s');
        $b['foto_pohon']=$k->foto_pohon;
        $b['latitude']=$k->latitude;
        $b['longitude']=$k->longitude;
        $b['diameter']=$k->diameter;
        $b['tinggi']=$k->tinggi;
        $b['keliling']=$k->keliling;
        $b['tgl_exp']=$k->tgl_exp;
        
        
        $carifototransaksi=Confirmasi::where('invoice',$k->invoice)->first();
        
        if($carifototransaksi){
        $foto=$carifototransaksi->foto;    
        }else{
            $foto="";    
        }
        
         $cariid=Confirmasi::where('invoice',$k->invoice)->first();
        
        if($cariid){
        $idnya=$cariid->id;    
        }else{
            $idnya=0;    
        }
        
        $b['foto']=$foto;
        $b['idconfirmasi']=$idnya;
        
         $cekfoto=Confirmasi::where('invoice',$k->invoice)->first();
          if($cekfoto){
        $fotopembayaran=$cekfoto->foto;    
        }else{
            $fotopembayaran="";    
        }
         
         
        // dd($cekfoto);
       
          $b['fotopembayaran'] = !empty($fotopembayaran)
              ? $request->getSchemeAndHttpHost().str_replace('/index.php', '', $request->getBaseUrl()).'/upload/slider/'.$fotopembayaran
              : "";
          $b['desa']=$k->desa;
          // label tampilan desa (kelola lokasi) — desa internal satu kata
          $b['desa_label']=$desaRow && $desaRow->label ? $desaRow->label : $k->desa;
          $b['kecamatan']=$desaRow ? $desaRow->kecamatan : "";
          $b['kabupaten']=$desaRow ? $desaRow->kabupaten : "";
          $b['provinsi']=$desaRow ? $desaRow->provinsi : "";
          $b['confirmasiid']=$confirmid;
        

        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }

  }





  public function sendNotifkepengurus(Request $request){

    $idpohon=$request->idpohon;
    $caripohon=Pohon::where('idpohon',$request->idpohon)->first();
    $caripohon->adopted="adopted";
    $caripohon->update();
    
    
    
    $namapohon=$caripohon->localname;
    $namadesa=$caripohon->desa;
    $caripengurus=Desa::where('nama',$namadesa)->first();

    // Kirim ke SEMUA petugas desa ini (pivot desa_petugas).
    if ($caripengurus) {
        $semuapetugas=DesaPetugas::where('iddesa',$caripengurus->id)->pluck('idpetugas');
        foreach ($semuapetugas as $idpengurus) {
            $carimember=Member::find($idpengurus);
            if (!$carimember) { continue; }

            $isip = "Permintaan Taging kode {$idpohon}, Nama Pohon: {$namapohon}";
            $isipen = "Tagging request code {$idpohon}, Tree Name: {$namapohon}";
            $pesan=new Pesan();
            $pesan->idmember=$idpengurus;
            $pesan->pesan=$isip;
            $pesan->pesan_en=$isipen;
            $pesan->link='/admin/tagging';
            $pesan->status="noread";
            $pesan->save();
            $this->kirimPush($idpengurus, 'Taging Pohon', $isip);
        }
    }


}



  public function sendNotif(Request $request){
      $this->notifikasiCheckoutAdmin($request->iduser);
}



    public function mytrees(Request $request){
      $iduser=$request->iduser;
      // idpohon tak unik di data_pohon → dedup MIN(id) agar join 1:1 (anti fan-out)
      $data=Dataadopsi::join(
          DB::raw('(SELECT idpohon, MIN(id) AS pmin_id FROM data_pohon GROUP BY idpohon) pmin'),
          'data_adopsi.idpohon','=','pmin.idpohon')
      ->join('data_pohon','data_pohon.id','=','pmin.pmin_id')
     // ->join('desa','data_adopsi.desa','=','desa.nama')
      ->where('data_adopsi.pengasuh',$iduser)
      ->orderBy('data_adopsi.tgl_adopt','desc')
      ->orderBy('data_adopsi.id','desc')
      ->get(['data_adopsi.*','data_pohon.localname','data_pohon.foto_pohon']);
      if(count($data)>0){
        // Label tampilan desa (kelola lokasi, mis. "Pondok Parian Lunang") —
        // data_adopsi.desa menyimpan nama internal satu kata.
        $labelDesa = Desa::pluck('label', 'nama');
        $items = array();
        foreach ($data as $k) {
          $b['id'] = $k->id;
          $b['idpohon'] = $k->idpohon;
          $b['pengasuh']=$k->pengasuh;
          $b['nama']=$this->namaSertifikat($k);
          $b['nama_tagging']=$k->nama;
          $b['nama_sertifikat']=$k->nama_sertifikat;
          $b['price']=$k->price;
          $b['cur']=$k->cur;
          $b['methode']=$k->methode;
          $b['tgl_adopt']=$k->tgl_adopt;
          $b['gfrom']=$k->gfrom;
          $b['certnum']=$k->certnum;
          $b['dur']=$k->dur;
          $b['memo']=$k->memo;
          $b['admin']=$k->admin;
          $b['proses']=$k->proses;
          $b['invoice']=$k->invoice;
          $b['localname']=$k->localname;
          $b['created_at']=$k->created_at->format('d-M-Y h:m:s');
          $b['foto_pohon']=$k->foto_pohon;
          $b['desa']=$k->desa;
          $b['desa_label']=$labelDesa->get($k->desa) ?: $k->desa;
          $b['tgl_exp']=$k->tgl_exp;
          $cekconfirm=Confirmasi::where('invoice',$k->invoice)->first();
          if($cekconfirm){
              $a=$cekconfirm->confirmation;
          }else{
              $a="";
          }
       
          $b['confirm']=$a;
          
          
          array_push($items, $b);
        }
        return response()->json($items);
      }else {
        $items = array();
        array_push($items);
        return response()->json($items);
      }




    }




  public function adopsi(Request $request){
    $tanggal=Date('Y-m-d');
    $cari=Pohon::where('id',$request->id)->first();
    $idpohon=$cari->idpohon;
    $desa=$cari->desa;
 

    $carimember=Member::where('id',$request->iduser)->first();
    $nama=$carimember->name;
    
    $data=new Dataadopsi();
    $data->idpohon=$idpohon;
    $data->desa=$desa;
    $data->pengasuh=$request->input('iduser');
    $data->nama=$nama;
    $data->price=$request->input('price');
    $data->cur="IDR";
    $data->methode="Transfer";
    $data->tgl_adopt=$tanggal;
    $data->gfrom=0;
    $data->certnum="";
    $data->memo=$request->input('memo');
    $data->admin=0;
    $data->proses=1;
    $data->invoice=0;
    $data->dur=$request->input('dur');
    $data->save(); 
    return response()->json([
      'value' =>"200",
      'message'=>"Successfully added to the basket please make payment"
    ]);   



  }


  public function toadopt(Request $request){

    $tanggal=Date('Y-m-d');
    $data=new Tobasket();
    $data->id_pohon=$request->input('id_pohon');
    $data->id_member=$request->input('id_member');
    $data->y=$request->input('years');
    
    
    
    
    $data->gift_to=0;
    $data->pesan=$request->input('pesan');
    $data->tanggal=$tanggal;
    $data->nama=$request->input('nama');
    $data->kurs=14000;
    $harga=Datapohon::where('idpohon',$request->input('id_pohon'))->first();
    dd($harga->harga);
    
    
    
    $data->subtotal=$request->input('years');
    
    
    
    $data->save();
    return response()->json([
      'code' =>"200",
      'message'=>"Successfully added to the basket please make payment"
     
       ]);


  }


  public function getnoadmin(){
    $data=Noadmin::all();
    if(count($data)>0){
      $items = array();
      foreach ($data as $k) {
        $b['id'] = $k->id;
        $b['nomer_admin'] = $k->nomer_admin;
                      
        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }
  }

  // ===== CRUD nomor WA admin (tabel kontak_admin) =====

  public function tambahnoadmin(Request $request){
    $nomer = trim((string)$request->input('nomer'));
    if ($nomer === '') {
      return response()->json(['value' => '400', 'pesan' => 'Nomor WA wajib diisi'], 400);
    }
    $n = new Noadmin();
    $n->nomer_admin = $nomer;
    $n->save();
    return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $n->id]);
  }

  public function editnoadmin(Request $request){
    $n = Noadmin::find($request->id);
    if (!$n) {
      return response()->json(['value' => '404', 'pesan' => 'Nomor tidak ditemukan'], 404);
    }
    $nomer = trim((string)$request->input('nomer'));
    if ($nomer === '') {
      return response()->json(['value' => '400', 'pesan' => 'Nomor WA wajib diisi'], 400);
    }
    $n->nomer_admin = $nomer;
    $n->save();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  public function hapusnoadmin(Request $request){
    $n = Noadmin::find($request->id);
    if (!$n) {
      return response()->json(['value' => '404', 'pesan' => 'Nomor tidak ditemukan'], 404);
    }
    $n->delete();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }



  // ===== CRUD akun media sosial (tabel sosmed) — footer web =====

  private function validasiSosmed(Request $request){
    $ikon = trim((string)$request->input('ikon'));
    $label = trim((string)$request->input('label'));
    $url = trim((string)$request->input('url'));
    $ikonBoleh = ['instagram', 'facebook', 'youtube', 'x', 'tiktok', 'linkedin', 'whatsapp', 'website'];
    if (!in_array($ikon, $ikonBoleh, true)) {
      return [null, response()->json(['value' => '400', 'pesan' => 'Ikon tidak dikenal'], 400)];
    }
    if ($label === '') {
      $label = ucfirst($ikon);
    }
    if (!preg_match('#^https?://#i', $url)) {
      return [null, response()->json(['value' => '400', 'pesan' => 'URL harus diawali http:// atau https://'], 400)];
    }
    return [['ikon' => $ikon, 'label' => mb_substr($label, 0, 60), 'url' => $url], null];
  }

  public function getsosmed(){
    return response()->json(
      Sosmed::orderBy('id')->get(['id', 'ikon', 'label', 'url'])
    );
  }

  public function tambahsosmed(Request $request){
    [$data, $err] = $this->validasiSosmed($request);
    if ($err) return $err;
    $s = Sosmed::create($data);
    return response()->json(['value' => '200', 'pesan' => 'Akun sosmed ditambahkan', 'id' => $s->id]);
  }

  public function editsosmed(Request $request){
    $s = Sosmed::find($request->id);
    if (!$s) {
      return response()->json(['value' => '404', 'pesan' => 'Akun sosmed tidak ditemukan'], 404);
    }
    [$data, $err] = $this->validasiSosmed($request);
    if ($err) return $err;
    $s->update($data);
    return response()->json(['value' => '200', 'pesan' => 'Akun sosmed diperbarui']);
  }

  public function hapussosmed(Request $request){
    $s = Sosmed::find($request->id);
    if (!$s) {
      return response()->json(['value' => '404', 'pesan' => 'Akun sosmed tidak ditemukan'], 404);
    }
    $s->delete();
    return response()->json(['value' => '200', 'pesan' => 'Akun sosmed dihapus']);
  }




  public function tobasket(Request $request){
    $this->bukaBekuKedaluwarsa();
    
    // Tolak pohon yang dibekukan, dipesan admin, atau sudah diambil orang lain
    // — berlaku untuk web & aplikasi mobile (satu pintu validasi di API).
    $pohonBasket = Pohon::where('idpohon', $request->input('id_pohon'))->first();
    if (!$this->pohonBisaDiadopsi($pohonBasket)) {
      return response()->json([
        'code' => "409",
        'message' => "Pohon sudah tidak tersedia untuk diadopsi",
      ], 409);
    }

    $cektroli=Tobasket::where([['id_pohon',$request->input('id_pohon')],['id_member',$request->input('id_member')]])->first();
    
    if($cektroli){
          return response()->json([
      'code' =>"205",
      'message'=>"Allready To My Basket"
     
       ]);
    }else{
        
    $tanggal=Date('Y-m-d');
    $data=new Tobasket();
    $data->id_pohon=$request->input('id_pohon');
    $data->id_member=$request->input('id_member');
    $data->y=$request->input('years');
    $data->gift_to=0;
    // '' dikonversi middleware jadi NULL → kolom NOT NULL menolak; adopsi
    // non-hadiah mengirim nama/pesan kosong.
    $data->pesan=$request->input('pesan') ?? '';
    $data->tanggal=$tanggal;
    $data->nama=$request->input('nama') ?? '';
    $data->kurs=14000;
    $harga=Pohon::where('idpohon',$request->input('id_pohon'))->first();
    $data->subtotal=$request->input('years')*$harga->harga;
    $data->save();
    return response()->json([
      'code' =>"200",
      'message'=>"Successfully added to the basket please make payment"
     
       ]);
    }




  }


  public function getrekening(){
    $data=Rekening::all();
    if(count($data)>0){
      $items = array();
      foreach ($data as $k) {
        $b['id'] = $k->id;
        $b['atas_nama'] = $k->atas_nama;
        $b['nama_bank']=$k->nama_bank;
        $b['no_rek']=$k->no_rek;
        $b['icon']=$k->icon;
        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }
  

  }
  
  public function getpohondesafilter(Request $request){
    $desa=$request->namadesa;
    $status=$request->status;
    $data=Pohon::where([['desa',$desa],['adopted',$status]])->get();
    if(count($data)>0){
      $items = array();
      foreach ($data as $k) {
        $b['id'] = $k->id;
        $b['gpscode'] = $k->gpscode;
        $b['latitude'] = $k->latitude;
        $b['longitude'] = $k->longitude;
        $b['desa'] = $k->desa;
        $b['idpohon'] = $k->idpohon;
        $b['species'] = $k->species;
        $b['family'] = $k->family;
        $b['localname'] = $k->localname;
        $b['status'] = $k->status;
        $b['jenis'] = $k->jenis;
        $b['diameter'] = $k->diameter;
        $b['tinggi'] = $k->tinggi;
        $b['keliling'] = $k->keliling;
        $b['dpl'] = $k->dpl;
        $b['slope'] = $k->slope;
        $b['manfaat'] = $k->manfaat;
        $b['soil'] = $k->soil;
        $b['surveyor'] = $k->surveyor;
        $b['tgl_survey'] = $k->tgl_survey;
        $b['fotografer'] = $k->fotografer;
        $b['dilihat'] = $k->dilihat;
        $b['hit'] = $k->hit;
        $b['beku'] = $k->beku;
        $b['beku_alasan'] = $k->beku_alasan;
        $b['beku_sampai'] = $k->beku_sampai;
        $b['reserved_admin'] = (int) ($k->reserved_admin ?? 0);
        $b['reserved_name'] = $k->reserved_name;
        $b['mitra_id'] = $k->mitra_id ? (int) $k->mitra_id : null;
        $b['reserved_at'] = $k->reserved_at;
        $b['score'] = $k->score;
        $b['tgl_pesan'] = $k->tgl_pesan;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['price'] = $k->price;
        $b['cur'] = $k->cur;
        $b['adopted'] = $k->adopted;
        $b['dur'] = $k->dur;
        $b['methode'] = $k->methode;
        $caripengasuh=Member::where("id",$k->pengasuh)->first();
        if($caripengasuh){
            $namapengasuh=$caripengasuh->name;
        }else{
            $namapengasuh="-";
        }
        $b['pengasuh'] = $namapengasuh;
        $b['gfrom'] = $k->gfrom;
        $b['nama'] = $k->nama;
        $b['catatan'] = $k->catatan;
        $b['admin'] = $k->admin;
        $b['proses'] = $k->proses;
        $b['keterangan'] = $k->keterangan;
        $b['qrcode'] = $k->qrcode;
        $b['harga'] = $k->harga;
        $b['asl'] = $k->asl;
        $b['foto_pohon'] = $k->foto_pohon;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['highlight'] = $k->highlight;
         $cariexp=Dataadopsi::where("idpohon",$k->idpohon)->first();
        if($cariexp){
            $exp=$cariexp->tgl_exp;
        }else{
            $exp="-";
        }
        $b['tgl_exp'] = $exp;
       
                
        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }

  }


  public function getpohondesa(Request $request){
    $desa=$request->namadesa;
    $status=$request->status;
    $data=Pohon::where('desa',$desa)->get();
    if(count($data)>0){
      $items = array();
      foreach ($data as $k) {
        $b['id'] = $k->id;
        $b['gpscode'] = $k->gpscode;
        $b['latitude'] = $k->latitude;
        $b['longitude'] = $k->longitude;
        $b['desa'] = $k->desa;
        $b['idpohon'] = $k->idpohon;
        $b['species'] = $k->species;
        $b['family'] = $k->family;
        $b['localname'] = $k->localname;
        $b['status'] = $k->status;
        $b['jenis'] = $k->jenis;
        $b['diameter'] = $k->diameter;
        $b['tinggi'] = $k->tinggi;
        $b['keliling'] = $k->keliling;
        $b['dpl'] = $k->dpl;
        $b['slope'] = $k->slope;
        $b['manfaat'] = $k->manfaat;
        $b['soil'] = $k->soil;
        $b['surveyor'] = $k->surveyor;
        $b['tgl_survey'] = $k->tgl_survey;
        $b['fotografer'] = $k->fotografer;
        $b['dilihat'] = $k->dilihat;
        $b['hit'] = $k->hit;
        $b['beku'] = $k->beku;
        $b['beku_alasan'] = $k->beku_alasan;
        $b['beku_sampai'] = $k->beku_sampai;
        $b['reserved_admin'] = (int) ($k->reserved_admin ?? 0);
        $b['reserved_name'] = $k->reserved_name;
        $b['mitra_id'] = $k->mitra_id ? (int) $k->mitra_id : null;
        $b['reserved_at'] = $k->reserved_at;
        $b['score'] = $k->score;
        $b['tgl_pesan'] = $k->tgl_pesan;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['price'] = $k->price;
        $b['cur'] = $k->cur;
        $b['adopted'] = $k->adopted;
        $b['dur'] = $k->dur;
        $b['methode'] = $k->methode;
          $caripengasuh=Member::where("id",$k->pengasuh)->first();
        if($caripengasuh){
            $namapengasuh=$caripengasuh->name;
        }else{
            $namapengasuh="-";
        }
        $b['pengasuh'] = $namapengasuh;
        $b['gfrom'] = $k->gfrom;
        $b['nama'] = $k->nama;
        $b['catatan'] = $k->catatan;
        $b['admin'] = $k->admin;
        $b['proses'] = $k->proses;
        $b['keterangan'] = $k->keterangan;
        $b['qrcode'] = $k->qrcode;
        $b['harga'] = $k->harga;
        $b['asl'] = $k->asl;
        $b['foto_pohon'] = $k->foto_pohon;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['highlight'] = $k->highlight;
         $cariexp=Dataadopsi::where("idpohon",$k->idpohon)->first();
        if($cariexp){
            $exp=$cariexp->tgl_exp;
        }else{
            $exp="-";
        }
        $b['tgl_exp'] = $exp;
       
                
        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }

  }


  public function getdesa(){

    $data=Desa::all();
    if(count($data)>0){
      // Hitung semua desa dalam 1 query agregat (dulu: 3 query count
      // full-scan per desa → puluhan detik saat cache DB dingin).
      $counts = Pohon::selectRaw(
        "desa, SUM(adopted = 'adopted') AS j_adopted, SUM(adopted = 'available') AS j_available, COUNT(*) AS j_total"
      )->groupBy('desa')->get()->keyBy('desa');

      $adminIds = $data->pluck('admin_desa')->unique()->filter();
      $admins = Member::whereIn('id', $adminIds)->pluck('name', 'id');

      // Foto per desa: kolom desa.foto bila diisi, selain itu foto pohon
      // pertama desa itu (pohon masing-masing desa 100% ber-foto_pohon).
      $fotos = Pohon::whereIn('id', function ($q) {
        $q->selectRaw('MIN(id)')->from((new Pohon)->getTable())
          ->whereRaw("IFNULL(foto_pohon,'') <> ''")->groupBy('desa');
      })->pluck('foto_pohon', 'desa');

      // Donasi per desa (definisi sama totalDanaTerkumpul: data_adopsi legacy
      // tanpa baris confirmation + order terverifikasi) — total & tahun berjalan.
      $donasi = DB::table('data_adopsi as a')
        ->leftJoin('confirmation as c', 'c.invoice', '=', 'a.invoice')
        ->where(function ($q) { $q->whereNull('c.id')->orWhere('c.confirmation', 'yes'); })
        ->selectRaw("a.desa, SUM(a.price) AS j_total, SUM(IF(YEAR(a.tgl_adopt) = YEAR(CURDATE()), a.price, 0)) AS j_tahun")
        ->groupBy('a.desa')
        ->get()->keyBy('desa');

      $items = array();
      foreach ($data as $k) {
        $b['id'] = $k->id;
        $b['nama'] = $k->nama;
        $b['profil']=$k->profil;
        $b['latitude']=$k->latitude;
        $b['longitude']=$k->longitude;
        $b['foto'] = ($k->foto !== null && $k->foto !== '')
          ? $k->foto
          : ($fotos[$k->nama] ?? $fotos[$k->label] ?? null);
        // Kolom asli desa.foto — membedakan foto kustom vs fallback foto pohon.
        $b['foto_raw'] = $k->foto;
        $b['hutan_desa']=$k->hutan_desa;

        $kunciAlternatif = strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string)$k->nama));
        $c = $counts->get($k->nama) ?: $counts->get($k->label) ?: $counts->get($kunciAlternatif);
        $b['adopted']=$c ? (int)$c->j_adopted : 0;

        $b['available']=$c ? (int)$c->j_available : 0;

        $b['total']=$c ? (int)$c->j_total : 0;

        $dn = $donasi->get($k->nama) ?: $donasi->get($k->label) ?: $donasi->get($kunciAlternatif);
        $b['donasi'] = $dn ? (int)$dn->j_total : 0;
        $b['donasi_tahun'] = $dn ? (int)$dn->j_tahun : 0;

        $b['provinsi']=$k->provinsi;
        $b['kecamatan']=$k->kecamatan;
        $b['kabupaten']=$k->kabupaten;
        $b['admin_desa']=$admins[$k->admin_desa] ?? "-";
        $b['admin_desa_id']=$k->admin_desa ? (int) $k->admin_desa : null;
        $b['label']=$k->label;
        $b['slug']=$k->label ?: $kunciAlternatif;
        $b['kode_cert']=$k->kode_cert;
        $b['kode_pohon']=$k->kode_pohon;
        $b['skema']=$k->skema;
        $b['aktif']=(int)$k->aktif;

        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }
  }

  // ==== CRUD Data Lokasi (kelola desa/lokasi web admin) ====
  // Kolom desa di luar fillable model → assign property per-field.

  public function tambahlokasi(Request $request){
    $nama = strtolower(trim((string)$request->input('nama')));
    if ($nama === '') {
      return response()->json(['value'=>400,'pesan'=>'Nama desa wajib diisi']);
    }
    if (Desa::where('nama',$nama)->exists()) {
      return response()->json(['value'=>400,'pesan'=>'Nama desa sudah dipakai']);
    }
    [$fotoUrl, $fotoErr] = $this->prosesFotoLokasi($request);
    if ($fotoErr) return $fotoErr;
    $d = new Desa;
    $d->nama = $nama;
    $d->label = $request->input('label');
    $d->kode_cert = $request->input('kode_cert');
    $d->kode_pohon = $request->input('kode_pohon');
    $d->kecamatan = $request->input('kecamatan');
    $d->kabupaten = $request->input('kabupaten');
    $d->provinsi = $request->input('provinsi');
    $d->skema = $request->input('skema');
    $d->latitude = $request->input('latitude');
    $d->longitude = $request->input('longitude');
    $d->profil = $request->input('profil');
    $d->foto = $fotoUrl ?? $request->input('foto');
    $d->aktif = (int)$request->input('aktif', 1) === 1 ? 1 : 0;
    $d->save();
    return response()->json(['value'=>200,'id'=>$d->id,'pesan'=>'Lokasi ditambahkan']);
  }

  public function editlokasi(Request $request){
    $id = $request->input('id');
    $d = Desa::find($id);
    if (!$d) {
      return response()->json(['value'=>404,'pesan'=>'Lokasi tidak ditemukan']);
    }
    $namaBaru = strtolower(trim((string)$request->input('nama')));
    $ubahNama = $request->has('nama') && $namaBaru !== '' && $namaBaru !== $d->nama;
    if ($ubahNama && Desa::where('nama',$namaBaru)->where('id','!=',$id)->exists()) {
      return response()->json(['value'=>400,'pesan'=>'Nama desa sudah dipakai']);
    }
    // Unggahan menimpa kolom foto; tanpa unggahan perilaku lama (input foto).
    [$fotoUrl, $fotoErr] = $this->prosesFotoLokasi($request);
    if ($fotoErr) return $fotoErr;

    DB::transaction(function () use ($d, $request, $ubahNama, $namaBaru, $fotoUrl) {
      $namaLama = $d->nama;
      if ($request->has('nama') && $namaBaru !== '') $d->nama = $namaBaru;
      if ($request->has('label')) $d->label = $request->input('label');
      if ($request->has('kode_cert')) $d->kode_cert = $request->input('kode_cert');
      if ($request->has('kode_pohon')) $d->kode_pohon = $request->input('kode_pohon');
      if ($request->has('kecamatan')) $d->kecamatan = $request->input('kecamatan');
      if ($request->has('kabupaten')) $d->kabupaten = $request->input('kabupaten');
      if ($request->has('provinsi')) $d->provinsi = $request->input('provinsi');
      if ($request->has('skema')) $d->skema = $request->input('skema');
      if ($request->has('latitude')) $d->latitude = $request->input('latitude');
      if ($request->has('longitude')) $d->longitude = $request->input('longitude');
      if ($request->has('profil')) $d->profil = $request->input('profil');
      if ($fotoUrl !== null) $d->foto = $fotoUrl;
      elseif ($request->has('foto')) $d->foto = $request->input('foto');
      if ($request->has('aktif')) $d->aktif = (int)$request->input('aktif') === 1 ? 1 : 0;
      $d->save();

      // nama desa = string join di data_pohon & data_adopsi → ikut dipindahkan
      if ($ubahNama) {
        Pohon::where('desa',$namaLama)->update(['desa'=>$namaBaru]);
        Dataadopsi::where('desa',$namaLama)->update(['desa'=>$namaBaru]);
      }
    });
    return response()->json(['value'=>200,'pesan'=>'Lokasi diperbarui']);
  }

  public function hapuslokasi(Request $request){
    $id = $request->input('id');
    $d = Desa::find($id);
    if (!$d) {
      return response()->json(['value'=>404,'pesan'=>'Lokasi tidak ditemukan']);
    }
    $jml = Pohon::where('desa',$d->nama)->count();
    if ($jml > 0) {
      return response()->json(['value'=>409,'pesan'=>"Masih ada {$jml} pohon di lokasi ini — pindahkan/hapus pohonnya dulu"]);
    }
    DB::transaction(function () use ($d) {
      DesaPetugas::where('iddesa',$d->id)->delete();
      $d->delete();
    });
    return response()->json(['value'=>200,'pesan'=>'Lokasi dihapus']);
  }

//untuk mengambiil data profil
  public function getprofil(Request $request){
        $id=$request->id;
      //  $data=Blog::join('member','blog.idmember','=','member.id')
        // Select eksplisit + alias: kolom id/foto bentrok antara member dan
        // desa/desa_petugas — select * membuat mysqlnd menimpa nilai member
        // dengan kolom tabel terakhir (id jadi desa.id, foto jadi desa.foto).
        $data=Member::join('desa_petugas','desa_petugas.idpetugas','=','member.id')
            ->join('desa','desa.id','=','desa_petugas.iddesa')
            ->where("member.id",$id)
            ->select(
                'member.id as id','member.name as name','member.emaile as emaile',
                'member.hp as hp','member.admin as admin','member.foto as foto',
                'member.job as job','member.address as address',
                'desa.nama as nama_desa'
            )
            ->first();
        if($data){
          return response()->json([
            'id' =>$data->id ,
            'name' => $data->name,
            'emaile' => $data->emaile,
            'hp' => $data->hp,
            'admin' => $data->admin,
            'desa' => $data->nama_desa,
            'foto' => $data->foto ?: '',
            'job' => $data->job,
            'address' => $data->address,


             ]);
        }else{

              $data1=Member::where("member.id",$id)->first();
            if($data1){
                   return response()->json([
            'id' =>$data1->id ,
            'name' => $data1->name,
            'emaile' => $data1->emaile,
            'hp' => $data1->hp,
            'admin' => $data1->admin,
            'foto' => $data1->foto ?: '',
            'job' => $data1->job,
            'address' => $data1->address,



             ]);
            }
            
            
          return response()->json([
            'id' =>"",
            'name' =>"",
            'emaile' =>"",
            'hp' =>"",
            
             ]);
        }


  }


  public function filtertrees(Request $request){
    $this->bukaBekuKedaluwarsa();
    $this->kedaluwarsaPembayaran();
    $status=$request->adopted;
    $data=Pohon::where('adopted',$status)->get();

    if(count($data)>0){
      // Dulu: 2 query tambahan per pohon (nama pengasuh + tgl_exp) → 6000+
      // query untuk 3000 pohon. Sekarang cukup 2 query whereIn besar.
      $pengasuhIds = $data->pluck('pengasuh')->unique()->filter();
      $namaPengasuh = Member::whereIn('id', $pengasuhIds)->pluck('name', 'id')->all();

      // first() dulu = baris data_adopsi ber-id terkecil per idpohon.
      $expMap = [];
      $adopsiCount = [];
      foreach (Dataadopsi::whereIn('idpohon', $data->pluck('idpohon')->unique())->orderBy('id')->get() as $row) {
        if (!array_key_exists($row->idpohon, $expMap)) {
          $expMap[$row->idpohon] = $row->tgl_exp;
        }
        $adopsiCount[$row->idpohon] = ($adopsiCount[$row->idpohon] ?? 0) + 1;
      }

      $items = array();
      foreach ($data as $k) {
        $b['id'] = $k->id;
        $b['gpscode'] = $k->gpscode;
        $b['latitude'] = $k->latitude;
        $b['longitude'] = $k->longitude;
        $b['desa'] = $k->desa;
        $b['idpohon'] = $k->idpohon;
        $b['species'] = $k->species;
        $b['family'] = $k->family;
        $b['localname'] = $k->localname;
        $b['status'] = $k->status;
        $b['jenis'] = $k->jenis;
        $b['diameter'] = $k->diameter;
        $b['tinggi'] = $k->tinggi;
        $b['keliling'] = $k->keliling;
        $b['dpl'] = $k->dpl;
        $b['slope'] = $k->slope;
        $b['manfaat'] = $k->manfaat;
        $b['soil'] = $k->soil;
        $b['surveyor'] = $k->surveyor;
        $b['tgl_survey'] = $k->tgl_survey;
        $b['fotografer'] = $k->fotografer;
        $b['dilihat'] = $k->dilihat;
        $b['hit'] = $k->hit;
        $b['beku'] = $k->beku;
        $b['beku_alasan'] = $k->beku_alasan;
        $b['beku_sampai'] = $k->beku_sampai;
        $b['reserved_admin'] = (int) ($k->reserved_admin ?? 0);
        $b['reserved_name'] = $k->reserved_name;
        $b['mitra_id'] = $k->mitra_id ? (int) $k->mitra_id : null;
        $b['reserved_at'] = $k->reserved_at;
        $b['score'] = $k->score;
        $b['tgl_pesan'] = $k->tgl_pesan;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['price'] = $k->price;
        $b['cur'] = $k->cur;
        $b['adopted'] = $k->adopted;
        $b['dur'] = $k->dur;
        $b['methode'] = $k->methode;
        $b['pengasuh'] = array_key_exists($k->pengasuh, $namaPengasuh) ? $namaPengasuh[$k->pengasuh] : "-";
        $b['gfrom'] = $k->gfrom;
        $b['nama'] = $k->nama;
        $b['catatan'] = $k->catatan;
        $b['admin'] = $k->admin;
        $b['proses'] = $k->proses;
        $b['keterangan'] = $k->keterangan;
        $b['qrcode'] = $k->qrcode;
        $b['harga'] = $k->harga;
        $b['asl'] = $k->asl;
        $b['foto_pohon'] = $k->foto_pohon;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['highlight'] = $k->highlight;
        $b['tgl_exp'] = array_key_exists($k->idpohon, $expMap) ? $expMap[$k->idpohon] : "-";
        $b['jml_adopsi'] = $adopsiCount[$k->idpohon] ?? 0;
       
                
        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }
}

  public function slider(){
    $data=Slider::all();
    /*
    $items = [];

    if ($data->count() > 0) {
        foreach ($data as $k) {
            $items[] = [
                'id' => $k->id,
                'judul' => $k->judul,
                'deskripsi' => $k->deskripsi,
                'gambar' => asset('assets/' . $k->gambar), // otomatis pakai base URL https kalau sudah SSL
            ];
        }
    }

    return response()->json($items, 200, [
        'Cache-Control' => 'max-age=86400, public',
        'Content-Type' => 'application/json'
    ]);
    
    */
    
    
    if(count($data)>0){
      $items=array();
      foreach($data as $k){
        $b['id'] = $k->id;
        $b['judul'] = $k->judul;
        $b['deskripsi'] = $k->deskripsi;
        $b['gambar'] = 'https://rest.pohonasuh.io/assets/' .$k->gambar;
        $b['button_label'] = $k->button_label;
        $b['button_url'] = $k->button_url;
        $b['button_aktif'] = (int)$k->button_aktif;

        array_push($items, $b);

      }
      return response()->json($items);
    }else{
      $items = array();
      array_push($items);
      return response()->json($items);
    }
    
    
    
  }



  // Template background sertifikat web — array polos (tanpa wrapper
  // {value,pesan}) karena dikonsumsi halaman publik sertifikat via apiGet.
  // Resolusi ?tpl=<id> terjadi web-side; link lama otomatis fallback
  // bila template dihapus/nonaktif.
  public function templatelist(){
    $data = TemplateSertifikat::orderBy('id')->get();
    $items = array();
    foreach ($data as $k) {
      $b['id'] = $k->id;
      $b['nama'] = $k->nama;
      $b['file'] = $k->file;
      $b['aktif'] = (int)$k->aktif;
      $b['utama'] = (int)$k->utama;
      array_push($items, $b);
    }
    return response()->json($items);
  }




  public function pohonhighlight(){
    $this->bukaBekuKedaluwarsa();
    $this->kedaluwarsaPembayaran();
    $data=Pohon::where([['highlight',1],['adopted','available']])->get();
    if(count($data)>0){
      // Peta nama pengasuh & tgl_exp (sama dgn endpoint daftar pohon lain) —
      // dulu tidak dibuat sehingga endpoint ini error 500.
      $pengasuhIds = $data->pluck('pengasuh')->filter()->unique()->values()->all();
      $namaPengasuhArr = \App\Models\Member::whereIn('id', $pengasuhIds)->pluck('name', 'id')->all();
      $kodePohon = $data->pluck('idpohon')->filter()->unique()->values()->all();
      $expArr = \App\Models\Dataadopsi::whereIn('idpohon', $kodePohon)
          ->get(['idpohon', 'tgl_exp'])
          ->keyBy('idpohon')
          ->map(function ($r) { return $r->tgl_exp; })->all();
      $items = array();
      foreach ($data as $k) {
        $b['id'] = $k->id;
        $b['gpscode'] = $k->gpscode;
        $b['latitude'] = $k->latitude;
        $b['longitude'] = $k->longitude;
        $b['desa'] = $k->desa;
        $b['idpohon'] = $k->idpohon;
        $b['species'] = $k->species;
        $b['family'] = $k->family;
        $b['localname'] = $k->localname;
        $b['status'] = $k->status;
        $b['jenis'] = $k->jenis;
        $b['diameter'] = $k->diameter;
        $b['tinggi'] = $k->tinggi;
        $b['keliling'] = $k->keliling;
        $b['dpl'] = $k->dpl;
        $b['slope'] = $k->slope;
        $b['manfaat'] = $k->manfaat;
        $b['soil'] = $k->soil;
        $b['surveyor'] = $k->surveyor;
        $b['tgl_survey'] = $k->tgl_survey;
        $b['fotografer'] = $k->fotografer;
        $b['dilihat'] = $k->dilihat;
        $b['hit'] = $k->hit;
        $b['beku'] = $k->beku;
        $b['beku_alasan'] = $k->beku_alasan;
        $b['beku_sampai'] = $k->beku_sampai;
        $b['reserved_admin'] = (int) ($k->reserved_admin ?? 0);
        $b['reserved_name'] = $k->reserved_name;
        $b['mitra_id'] = $k->mitra_id ? (int) $k->mitra_id : null;
        $b['reserved_at'] = $k->reserved_at;
        $b['score'] = $k->score;
        $b['tgl_pesan'] = $k->tgl_pesan;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['price'] = $k->price;
        $b['cur'] = $k->cur;
        $b['adopted'] = $k->adopted;
        $b['dur'] = $k->dur;
        $b['methode'] = $k->methode;
        
          $b['pengasuh'] = array_key_exists($k->pengasuh, $namaPengasuhArr)
            ? $namaPengasuhArr[$k->pengasuh]
            : '-';
        $b['gfrom'] = $k->gfrom;
        $b['nama'] = $k->nama;
        $b['catatan'] = $k->catatan;
        $b['admin'] = $k->admin;
        $b['proses'] = $k->proses;
        $b['keterangan'] = $k->keterangan;
        $b['qrcode'] = $k->qrcode;
        $b['harga'] = $k->harga;
        $b['asl'] = $k->asl;
        $b['foto_pohon'] = $k->foto_pohon;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['highlight'] = $k->highlight;
         $b['tgl_exp'] = array_key_exists($k->idpohon, $expArr)
            ? ($expArr[$k->idpohon] ?: '-')
            : '-';
       
                
        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }
}






  public function pohoncari(Request $request){
   // $data=Pohon::where([['highlight',2],['adopted','available']])->get();
     // Mendapatkan keyword pencarian dari request
    $keyword = $request->input('keyword', '');

    // Query dengan kondisi highlight, adopted, dan pencarian desa
    // Katalog "All Trees": pohon unggulan (1) dan katalog biasa (2) tampil.
    // Query builder menghindari hidrasi Eloquent untuk ~6.000 baris —
    // response turun dari ~13 detik menjadi <1 detik.
    $data = DB::table('data_pohon')
                 ->whereIn('highlight', [1, 2])
                 ->where('adopted', 'available')
                 ->when($keyword, function ($query, $keyword) {
                     return $query->where('desa', 'like', '%' . $keyword . '%');
                 })
                 ->get();

    
    
  //  $data=Pohon::all();
    if(count($data)>0){
      $items = array();
      foreach ($data as $k) {
        $b['id'] = $k->id;
        $b['gpscode'] = $k->gpscode;
        $b['latitude'] = $k->latitude;
        $b['longitude'] = $k->longitude;
        $b['desa'] = $k->desa;
        $b['idpohon'] = $k->idpohon;
        $b['species'] = $k->species;
        $b['family'] = $k->family;
        $b['localname'] = $k->localname;
        $b['status'] = $k->status;
        $b['jenis'] = $k->jenis;
        $b['diameter'] = $k->diameter;
        $b['tinggi'] = $k->tinggi;
        $b['keliling'] = $k->keliling;
        $b['dpl'] = $k->dpl;
        $b['slope'] = $k->slope;
        $b['manfaat'] = $k->manfaat;
        $b['soil'] = $k->soil;
        $b['surveyor'] = $k->surveyor;
        $b['tgl_survey'] = $k->tgl_survey;
        $b['fotografer'] = $k->fotografer;
        $b['dilihat'] = $k->dilihat;
        $b['hit'] = $k->hit;
        $b['beku'] = $k->beku;
        $b['beku_alasan'] = $k->beku_alasan;
        $b['beku_sampai'] = $k->beku_sampai;
        $b['reserved_admin'] = (int) ($k->reserved_admin ?? 0);
        $b['reserved_name'] = $k->reserved_name;
        $b['mitra_id'] = $k->mitra_id ? (int) $k->mitra_id : null;
        $b['reserved_at'] = $k->reserved_at;
        $b['score'] = $k->score;
        $b['tgl_pesan'] = $k->tgl_pesan;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['price'] = $k->price;
        $b['cur'] = $k->cur;
        $b['adopted'] = $k->adopted;
        $b['dur'] = $k->dur;
        $b['methode'] = $k->methode;
        
        $caripengasuh=Member::where("id",$k->pengasuh)->first();
        if($caripengasuh){
            $namapengasuh=$caripengasuh->name;
        }else{
            $namapengasuh="-";
        }
        
        $b['pengasuh'] = $namapengasuh;
        $b['gfrom'] = $k->gfrom;
        $b['nama'] = $k->nama;
        $b['catatan'] = $k->catatan;
        $b['admin'] = $k->admin;
        $b['proses'] = $k->proses;
        $b['keterangan'] = $k->keterangan;
        $b['qrcode'] = $k->qrcode;
        $b['harga'] = $k->harga;
        $b['asl'] = $k->asl;
        $b['foto_pohon'] = $k->foto_pohon;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['highlight'] = $k->highlight;
          $cariexp=Dataadopsi::where("idpohon",$k->idpohon)->first();
        if($cariexp){
            $exp=$cariexp->tgl_exp;
        }else{
            $exp="-";
        }
        
        
        $b['tgl_exp'] = $exp;
                
        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }
}



  public function pohon(Request $request){
   // $data=Pohon::where([['highlight',2],['adopted','available']])->get();
    $this->kedaluwarsaPembayaran();

      $keyword = $request->input('keyword', '');

    // Query dengan kondisi highlight, adopted, dan pencarian desa
    // Query builder + preload: hindari N+1 query pada ~6.000 baris.
    $data = DB::table('data_pohon')
                 ->whereIn('highlight', [1, 2])
                 ->where('adopted', 'available')
                 ->when($keyword, function ($query, $keyword) {
                     return $query->where('desa', 'like', '%' . $keyword . '%');
                 })
                 ->get();



    if(count($data)>0){
      $pengasuhIds = $data->pluck('pengasuh')->filter()->unique()->values()->all();
      $namaPengasuhArr = \App\Models\Member::whereIn('id', $pengasuhIds)->pluck('name', 'id')->all();
      $kodePohon = $data->pluck('idpohon')->filter()->unique()->values()->all();
      $adopsiRows = \App\Models\Dataadopsi::whereIn('idpohon', $kodePohon)
          ->get(['idpohon', 'tgl_exp']);
      $adopsiCount = $adopsiRows->countBy('idpohon')->all();
      $expArr = $adopsiRows->keyBy('idpohon')
          ->map(function ($r) { return $r->tgl_exp; })->all();
      $items = array();
      foreach ($data as $k) {
        $b['id'] = $k->id;
        $b['gpscode'] = $k->gpscode;
        $b['latitude'] = $k->latitude;
        $b['longitude'] = $k->longitude;
        $b['desa'] = $k->desa;
        $b['idpohon'] = $k->idpohon;
        $b['species'] = $k->species;
        $b['family'] = $k->family;
        $b['localname'] = $k->localname;
        $b['status'] = $k->status;
        $b['jenis'] = $k->jenis;
        $b['diameter'] = $k->diameter;
        $b['tinggi'] = $k->tinggi;
        $b['keliling'] = $k->keliling;
        $b['dpl'] = $k->dpl;
        $b['slope'] = $k->slope;
        $b['manfaat'] = $k->manfaat;
        $b['soil'] = $k->soil;
        $b['surveyor'] = $k->surveyor;
        $b['tgl_survey'] = $k->tgl_survey;
        $b['fotografer'] = $k->fotografer;
        $b['dilihat'] = $k->dilihat;
        $b['hit'] = $k->hit;
        $b['beku'] = $k->beku;
        $b['beku_alasan'] = $k->beku_alasan;
        $b['beku_sampai'] = $k->beku_sampai;
        $b['reserved_admin'] = (int) ($k->reserved_admin ?? 0);
        $b['reserved_name'] = $k->reserved_name;
        $b['mitra_id'] = $k->mitra_id ? (int) $k->mitra_id : null;
        $b['reserved_at'] = $k->reserved_at;
        $b['score'] = $k->score;
        $b['tgl_pesan'] = $k->tgl_pesan;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['price'] = $k->price;
        $b['cur'] = $k->cur;
        $b['adopted'] = $k->adopted;
        $b['dur'] = $k->dur;
        $b['methode'] = $k->methode;
        
        $b['pengasuh'] = array_key_exists($k->pengasuh, $namaPengasuhArr)
            ? $namaPengasuhArr[$k->pengasuh]
            : '-';
        $b['gfrom'] = $k->gfrom;
        $b['nama'] = $k->nama;
        $b['catatan'] = $k->catatan;
        $b['admin'] = $k->admin;
        $b['proses'] = $k->proses;
        $b['keterangan'] = $k->keterangan;
        $b['qrcode'] = $k->qrcode;
        $b['harga'] = $k->harga;
        $b['asl'] = $k->asl;
        $b['foto_pohon'] = $k->foto_pohon;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['highlight'] = $k->highlight;
        $b['tgl_exp'] = array_key_exists($k->idpohon, $expArr)
            ? ($expArr[$k->idpohon] ?: '-')
            : '-';
        $b['jml_adopsi'] = $adopsiCount[$k->idpohon] ?? 0;
                
        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }
}


  public function pohonbydesa(Request $request){
    $this->bukaBekuKedaluwarsa();
      $desa=$request->desa;

    // Data lama menyimpan desa dalam beberapa bentuk: nama lengkap
    // ("Rantau Kermas"), label tanpa spasi ("rantaukermas"), atau id_desa.
    // Terima ketiganya supaya filter lokasi tetap bekerja setelah migrasi.
    $values=array_filter(array_unique([$desa]));
    $info=Desa::where('nama', $desa)->orWhere('label', $desa)->first();
    if ($info) {
      $values[]=$info->nama;
      $values[]=$info->label;
      $values[]=strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string)$info->nama));
    }
    $data=Pohon::where('adopted','available')
      ->where(function($q) use ($values, $info) {
        $q->whereIn('desa', array_values($values));
        if ($info) $q->orWhere('iddesa', $info->id);
      })
      ->get();
  //  $data=Pohon::all();
    if(count($data)>0){
      $pengasuhIds = $data->pluck('pengasuh')->filter()->unique()->values()->all();
      $namaPengasuhArr = \App\Models\Member::whereIn('id', $pengasuhIds)->pluck('name', 'id')->all();
      $kodePohon = $data->pluck('idpohon')->filter()->unique()->values()->all();
      $adopsiRows = \App\Models\Dataadopsi::whereIn('idpohon', $kodePohon)
          ->get(['idpohon', 'tgl_exp']);
      $adopsiCount = $adopsiRows->countBy('idpohon')->all();
      $expArr = $adopsiRows->keyBy('idpohon')
          ->map(function ($r) { return $r->tgl_exp; })->all();
      $items = array();
      foreach ($data as $k) {
        $b['id'] = $k->id;
        $b['gpscode'] = $k->gpscode;
        $b['latitude'] = $k->latitude;
        $b['longitude'] = $k->longitude;
        $b['desa'] = $k->desa;
        $b['idpohon'] = $k->idpohon;
        $b['species'] = $k->species;
        $b['family'] = $k->family;
        $b['localname'] = $k->localname;
        $b['status'] = $k->status;
        $b['jenis'] = $k->jenis;
        $b['diameter'] = $k->diameter;
        $b['tinggi'] = $k->tinggi;
        $b['keliling'] = $k->keliling;
        $b['dpl'] = $k->dpl;
        $b['slope'] = $k->slope;
        $b['manfaat'] = $k->manfaat;
        $b['soil'] = $k->soil;
        $b['surveyor'] = $k->surveyor;
        $b['tgl_survey'] = $k->tgl_survey;
        $b['fotografer'] = $k->fotografer;
        $b['dilihat'] = $k->dilihat;
        $b['hit'] = $k->hit;
        $b['beku'] = $k->beku;
        $b['beku_alasan'] = $k->beku_alasan;
        $b['beku_sampai'] = $k->beku_sampai;
        $b['reserved_admin'] = (int) ($k->reserved_admin ?? 0);
        $b['reserved_name'] = $k->reserved_name;
        $b['mitra_id'] = $k->mitra_id ? (int) $k->mitra_id : null;
        $b['reserved_at'] = $k->reserved_at;
        $b['score'] = $k->score;
        $b['tgl_pesan'] = $k->tgl_pesan;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['price'] = $k->price;
        $b['cur'] = $k->cur;
        $b['adopted'] = $k->adopted;
        $b['dur'] = $k->dur;
        $b['methode'] = $k->methode;
        
        $b['pengasuh'] = array_key_exists($k->pengasuh, $namaPengasuhArr)
            ? $namaPengasuhArr[$k->pengasuh]
            : '-';
        $b['gfrom'] = $k->gfrom;
        $b['nama'] = $k->nama;
        $b['catatan'] = $k->catatan;
        $b['admin'] = $k->admin;
        $b['proses'] = $k->proses;
        $b['keterangan'] = $k->keterangan;
        $b['qrcode'] = $k->qrcode;
        $b['harga'] = $k->harga;
        $b['asl'] = $k->asl;
        $b['foto_pohon'] = $k->foto_pohon;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['highlight'] = $k->highlight;
        
        $b['tgl_exp'] = array_key_exists($k->idpohon, $expArr)
            ? ($expArr[$k->idpohon] ?: '-')
            : '-';
        $b['jml_adopsi'] = $adopsiCount[$k->idpohon] ?? 0;
                
        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }
}



  public function pohonmap(Request $request){
      
      
   $jumlah=$request->input('limit');
   if($jumlah==0){
         $data=Pohon::all();
   }else{
         $data=Pohon::all()->take($jumlah);
   }
    
  
    if(count($data)>0){
      $items = array();
      foreach ($data as $k) {
        $b['id'] = $k->id;
        $b['gpscode'] = $k->gpscode;
        $b['latitude'] = $k->latitude;
        $b['longitude'] = $k->longitude;
        $b['desa'] = $k->desa;
        $b['idpohon'] = $k->idpohon;
        $b['species'] = $k->species;
        $b['family'] = $k->family;
        $b['localname'] = $k->localname;
        $b['status'] = $k->status;
        $b['jenis'] = $k->jenis;
        $b['diameter'] = $k->diameter;
        $b['tinggi'] = $k->tinggi;
        $b['keliling'] = $k->keliling;
        $b['dpl'] = $k->dpl;
        $b['slope'] = $k->slope;
        $b['manfaat'] = $k->manfaat;
        $b['soil'] = $k->soil;
        $b['surveyor'] = $k->surveyor;
        $b['tgl_survey'] = $k->tgl_survey;
        $b['fotografer'] = $k->fotografer;
        $b['dilihat'] = $k->dilihat;
        $b['hit'] = $k->hit;
        $b['beku'] = $k->beku;
        $b['beku_alasan'] = $k->beku_alasan;
        $b['beku_sampai'] = $k->beku_sampai;
        $b['reserved_admin'] = (int) ($k->reserved_admin ?? 0);
        $b['reserved_name'] = $k->reserved_name;
        $b['mitra_id'] = $k->mitra_id ? (int) $k->mitra_id : null;
        $b['reserved_at'] = $k->reserved_at;
        $b['score'] = $k->score;
        $b['tgl_pesan'] = $k->tgl_pesan;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['price'] = $k->price;
        $b['cur'] = $k->cur;
        $b['adopted'] = $k->adopted;
        $b['dur'] = $k->dur;
        $b['methode'] = $k->methode;
        
        $caripengasuh=Member::where("id",$k->pengasuh)->first();
        if($caripengasuh){
            $namapengasuh=$caripengasuh->name;
        }else{
            $namapengasuh="-";
        }
        
        $b['pengasuh'] = $namapengasuh;
        $b['gfrom'] = $k->gfrom;
        $b['nama'] = $k->nama;
        $b['catatan'] = $k->catatan;
        $b['admin'] = $k->admin;
        $b['proses'] = $k->proses;
        $b['keterangan'] = $k->keterangan;
        $b['qrcode'] = $k->qrcode;
        $b['harga'] = $k->harga;
        $b['asl'] = $k->asl;
        $b['foto_pohon'] = $k->foto_pohon;
        $b['tgl_adopt'] = $k->tgl_adopt;
        $b['highlight'] = $k->highlight;
          $cariexp=Dataadopsi::where("idpohon",$k->idpohon)->first();
        if($cariexp){
            $exp=$cariexp->tgl_exp;
        }else{
            $exp="-";
        }
        
        
        $b['tgl_exp'] = $exp;
       // $b['location'] = (float)$k->latitude . "," . (float)$k->longitude;
               $b['location'] = [
                'latitude' => (float) $k->latitude,
                'longitude' => (float) $k->longitude
            ];
        array_push($items, $b);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }
}


  // Ringkasan pohon yang sedang dibekukan (beku="yes") untuk halaman admin
  // "Pembekuan Pohon". Sengaja tanpa query per baris (bedanya dengan
  // pohonmapall) supaya halaman tidak menggantung pada ribuan pohon.
  public function pohonbeku(Request $request){
    $this->bukaBekuKedaluwarsa();

    $data = Pohon::where('beku', 'yes')->get();

    $expMap = [];
    foreach (Dataadopsi::whereIn('idpohon', $data->pluck('idpohon')->unique())->orderBy('id')->get() as $row) {
      if (!array_key_exists($row->idpohon, $expMap)) {
        $expMap[$row->idpohon] = $row->tgl_exp;
      }
    }

    $items = array();
    $jumlahDesa = array();
    foreach ($data as $k) {
      $b['id'] = $k->id;
      $b['latitude'] = $k->latitude;
      $b['longitude'] = $k->longitude;
      $b['desa'] = $k->desa;
      $b['idpohon'] = $k->idpohon;
      $b['species'] = $k->species;
      $b['family'] = $k->family;
      $b['localname'] = $k->localname;
      $b['diameter'] = $k->diameter;
      $b['tinggi'] = $k->tinggi;
      $b['keliling'] = $k->keliling;
      $b['adopted'] = $k->adopted;
      $b['beku'] = $k->beku;
      $b['beku_alasan'] = $k->beku_alasan;
      $b['beku_sampai'] = $k->beku_sampai;
      $b['reserved_admin'] = (int) ($k->reserved_admin ?? 0);
      $b['reserved_name'] = $k->reserved_name;
      $b['price'] = $k->price;
      $b['cur'] = $k->cur;
      $b['harga'] = $k->harga;
      $b['foto_pohon'] = $k->foto_pohon;
      $b['highlight'] = $k->highlight;
      $b['tgl_exp'] = array_key_exists($k->idpohon, $expMap) ? $expMap[$k->idpohon] : "-";
      array_push($items, $b);

      $d = $k->desa;
      $jumlahDesa[$d] = isset($jumlahDesa[$d]) ? $jumlahDesa[$d] + 1 : 1;
    }

    return response()->json([
      'items' => $items,
      'desa' => (object) $jumlahDesa,
      'jumlah' => count($items),
    ]);
  }

  // Peta satu baris Pohon → array JSON (dipakai pohonmapall mode penuh
  // maupun mode paginasi).
  private function pohonBaris($k): array {
    $b['id'] = $k->id;
    $b['gpscode'] = $k->gpscode;
    $b['latitude'] = $k->latitude;
    $b['longitude'] = $k->longitude;
    $b['desa'] = $k->desa;
    $b['idpohon'] = $k->idpohon;
    $b['species'] = $k->species;
    $b['family'] = $k->family;
    $b['localname'] = $k->localname;
    $b['status'] = $k->status;
    $b['jenis'] = $k->jenis;
    $b['diameter'] = $k->diameter;
    $b['tinggi'] = $k->tinggi;
    $b['keliling'] = $k->keliling;
    $b['dpl'] = $k->dpl;
    $b['slope'] = $k->slope;
    $b['manfaat'] = $k->manfaat;
    $b['soil'] = $k->soil;
    $b['surveyor'] = $k->surveyor;
    $b['tgl_survey'] = $k->tgl_survey;
    $b['fotografer'] = $k->fotografer;
    $b['dilihat'] = $k->dilihat;
    $b['hit'] = $k->hit;
    $b['beku'] = $k->beku;
    $b['beku_alasan'] = $k->beku_alasan;
    $b['beku_sampai'] = $k->beku_sampai;
    $b['reserved_admin'] = (int) ($k->reserved_admin ?? 0);
    $b['reserved_name'] = $k->reserved_name;
    $b['mitra_id'] = $k->mitra_id ? (int) $k->mitra_id : null;
    $b['reserved_at'] = $k->reserved_at;
    $b['score'] = $k->score;
    $b['tgl_pesan'] = $k->tgl_pesan;
    $b['tgl_adopt'] = $k->tgl_adopt;
    $b['price'] = $k->price;
    $b['cur'] = $k->cur;
    $b['adopted'] = $k->adopted;
    $b['dur'] = $k->dur;
    $b['methode'] = $k->methode;

    $caripengasuh=Member::where("id",$k->pengasuh)->first();
    if($caripengasuh){
        $namapengasuh=$caripengasuh->name;
    }else{
        $namapengasuh="-";
    }

    $b['pengasuh'] = $namapengasuh;
    $b['gfrom'] = $k->gfrom;
    $b['nama'] = $k->nama;
    $b['catatan'] = $k->catatan;
    $b['admin'] = $k->admin;
    $b['proses'] = $k->proses;
    $b['keterangan'] = $k->keterangan;
    $b['qrcode'] = $k->qrcode;
    $b['harga'] = $k->harga;
    $b['asl'] = $k->asl;
    $b['foto_pohon'] = $k->foto_pohon;
    $b['tgl_adopt'] = $k->tgl_adopt;
    $b['highlight'] = $k->highlight;
    $cariexp=Dataadopsi::where("idpohon",$k->idpohon)->first();
    if($cariexp){
        $exp=$cariexp->tgl_exp;
    }else{
        $exp="-";
    }

    $b['tgl_exp'] = $exp;

    return $b;
  }

  // Status Pohon untuk aplikasi mobile (menu Admin). Logika sama dengan
  // halaman web /admin/status-pohon (src/lib/status-pohon.ts): status efektif,
  // filter provinsi/lokasi/tahun(riwayat adopsi)/bulan/pemilik/harga/cari,
  // urutan default terbaru diadopsi/dipesan — semuanya di server + paginasi.
  public function statuspohon(Request $request){
    $idmember = (int) $request->query('idmember', 0);
    $levelAdmin = $idmember > 0 ? Member::where('id', $idmember)->value('admin') : null;
    if ((int) $levelAdmin !== 1) {
      return response()->json(['message' => 'Menu ini hanya untuk admin.'], 403);
    }
    $this->bukaBekuKedaluwarsa();

    $kunci = function ($v) { return preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $v))); };
    $terbaca = function ($s) { return strpos($s, ' ') !== false || $s !== strtolower($s); };
    $tglValid = function ($v) {
      $s = trim((string) $v);
      return (preg_match('/^\d{4}-\d{2}-\d{2}/', $s) && strpos($s, '0000') !== 0) ? substr($s, 0, 10) : null;
    };

    // Lokasi: kolom desa di data_pohon kadang berisi desa.nama, kadang desa.label.
    $peta = [];
    foreach (Desa::all() as $d) {
      $label = trim(preg_replace('/\s+/', ' ', (string) $d->label));
      $nama = trim(preg_replace('/\s+/', ' ', (string) $d->nama));
      $tampil = ($label !== '' && $terbaca($label)) ? $label
        : (($nama !== '' && $terbaca($nama)) ? $nama : ucwords($label !== '' ? $label : $nama));
      $info = ['nama' => $nama, 'label' => $tampil, 'provinsi' => trim((string) $d->provinsi) ?: 'Lainnya'];
      foreach ([$kunci($nama), $kunci($label)] as $k) {
        if ($k !== '' && !isset($peta[$k])) $peta[$k] = $info;
      }
    }
    $lokasiDari = function ($desa) use ($peta, $kunci) {
      return $peta[$kunci($desa)] ?? ['nama' => (string) $desa, 'label' => (string) $desa, 'provinsi' => 'Lainnya'];
    };

    // Riwayat adopsi per pohon & tahun (adopsi terakhir di tahun itu).
    $riwayat = [];
    $rw = DB::table('data_adopsi as a')->leftJoin('member as m', 'm.id', '=', 'a.pengasuh')
      ->get(['a.desa', 'a.idpohon', 'a.tgl_adopt', 'a.nama', 'm.name as donatur']);
    foreach ($rw as $r) {
      $tgl = $tglValid($r->tgl_adopt);
      $kode = strtoupper(trim((string) $r->idpohon));
      if (!$tgl || $kode === '') continue;
      $k = $kunci($lokasiDari($r->desa)['nama']) . '|' . $kode;
      $y = substr($tgl, 0, 4);
      if (!isset($riwayat[$k][$y]) || $riwayat[$k][$y]['tgl'] < $tgl) {
        $riwayat[$k][$y] = ['tgl' => $tgl, 'pengasuh' => trim((string) ($r->donatur ?? $r->nama ?? ''))];
      }
    }

    $mentah = DB::table('data_pohon as p')
      ->leftJoin('member as m', 'm.id', '=', 'p.pengasuh')
      ->leftJoin('mitra as mt', 'mt.id', '=', 'p.mitra_id')
      ->get(['p.id', 'p.idpohon', 'p.localname', 'p.species', 'p.desa', 'p.harga', 'p.adopted', 'p.beku',
        'p.reserved_admin', 'p.reserved_name', 'p.mitra_id', 'p.tgl_adopt', 'p.tgl_pesan', 'p.foto_pohon',
        'm.name as nama_pengasuh', 'mt.nama as mitra_nama']);

    $pohon = [];
    foreach ($mentah as $t) {
      $adopted = strtolower((string) $t->adopted);
      if ((int) $t->reserved_admin === 1) $statusKey = 'RESERVED_ADMIN';
      elseif (strtolower((string) $t->beku) === 'yes') $statusKey = 'FROZEN';
      elseif ($adopted === 'adopted') $statusKey = 'ADOPTED';
      elseif ($t->mitra_id !== null) $statusKey = 'MITRA';
      elseif ($adopted === 'reserved') $statusKey = 'RESERVED';
      else $statusKey = 'AVAILABLE';
      $lok = $lokasiDari($t->desa);
      $tglA = $tglValid($t->tgl_adopt);
      $tglP = $tglValid($t->tgl_pesan);
      $pengasuh = trim((string) ($t->nama_pengasuh ?? ''));
      $rwp = $riwayat[$kunci($lok['nama']) . '|' . strtoupper(trim((string) $t->idpohon))] ?? [];
      if ($statusKey === 'ADOPTED' && $tglA && !isset($rwp[substr($tglA, 0, 4)])) {
        $rwp[substr($tglA, 0, 4)] = ['tgl' => $tglA, 'pengasuh' => $pengasuh];
      }
      $pohon[] = [
        't' => $t,
        'status' => $adopted === 'adopted' ? 'ADOPTED' : ($adopted === 'reserved' ? 'RESERVED' : 'AVAILABLE'),
        'statusKey' => $statusKey,
        'statusSekarang' => null,
        'lok' => $lok,
        'tglA' => $tglA,
        'tglP' => $tglP,
        'pengasuh' => $pengasuh,
        'riwayat' => $rwp,
        'tahunPesan' => ($statusKey === 'RESERVED' && $tglP) ? substr($tglP, 0, 4) : null,
        'harga' => (int) $t->harga,
      ];
    }

    $ambil = function ($k) use ($request) { return trim((string) $request->query($k, '')); };
    $provinsi = $ambil('provinsi');
    $desa = $ambil('desa');
    $q = strtolower($ambil('q'));
    $petaTab = ['diadopsi' => 'ADOPTED', 'tersedia' => 'AVAILABLE', 'dipesan' => 'RESERVED'];
    $tab = isset($petaTab[$ambil('status')]) ? $ambil('status') : '';
    $pemilik = in_array($ambil('pemilik'), ['mitra', 'individu'], true) ? $ambil('pemilik') : '';
    $urutOpsi = [
      'terbaru' => 'Terbaru diadopsi/dipesan',
      'terlama' => 'Terlama diadopsi/dipesan',
      'kode' => 'Kode pohon (A–Z)',
      'harga-tinggi' => 'Harga tertinggi',
      'harga-rendah' => 'Harga terendah',
    ];
    $urut = isset($urutOpsi[$ambil('urut')]) ? $ambil('urut') : 'terbaru';
    $perPage = min(100, max(5, (int) $request->query('per_page', 20)));
    $page = max(1, (int) $request->query('page', 1));

    // Filter dasar (provinsi, lokasi, cari) + mode tahun — sama dgn saringDasar web.
    $saringDasar = function ($f) use ($pohon) {
      $hasil = [];
      foreach ($pohon as $p) {
        $t = $p['t'];
        if ($f['provinsi'] !== '' && $p['lok']['provinsi'] !== $f['provinsi']) continue;
        if ($f['desa'] !== '' && $p['lok']['nama'] !== $f['desa']) continue;
        if ($f['q'] !== '') {
          $cocok = strpos(strtolower((string) $t->idpohon), $f['q']) !== false
            || strpos(strtolower((string) $t->localname), $f['q']) !== false
            || strpos(strtolower((string) $t->species), $f['q']) !== false
            || strpos(strtolower($p['pengasuh']), $f['q']) !== false
            || strpos(strtolower((string) $t->reserved_name), $f['q']) !== false;
          if (!$cocok) {
            foreach ($p['riwayat'] as $r) {
              if (strpos(strtolower($r['pengasuh']), $f['q']) !== false) { $cocok = true; break; }
            }
          }
          if (!$cocok) continue;
        }
        if ($f['tahun'] === '') { $hasil[] = $p; continue; }
        if (isset($p['riwayat'][$f['tahun']])) {
          $a = $p['riwayat'][$f['tahun']];
          $p['statusSekarang'] = $p['statusKey'];
          $p['status'] = 'ADOPTED';
          $p['statusKey'] = 'ADOPTED';
          $p['tglA'] = $a['tgl'];
          $p['pengasuh'] = $a['pengasuh'] !== '' ? $a['pengasuh'] : $p['pengasuh'];
          $hasil[] = $p;
        } elseif ($p['tahunPesan'] === $f['tahun']) {
          $hasil[] = $p;
        }
      }
      return $hasil;
    };
    $tanggalAktivitas = function ($p) {
      if ($p['statusKey'] === 'AVAILABLE') return null;
      if ($p['status'] === 'ADOPTED' && $p['tglA']) return $p['tglA'];
      return $p['tglP'] ?? $p['tglA'];
    };

    // Opsi filter (mengikuti provinsi & lokasi terpilih).
    $provinsiOpsi = array_values(array_unique(array_map(function ($l) { return $l['provinsi']; }, $peta)));
    sort($provinsiOpsi);
    // Semua lokasi dikirim (aplikasi menyaring per provinsi di lembar filter).
    $lokasiOpsi = [];
    foreach ($peta as $l) {
      $lokasiOpsi[$l['nama']] = ['value' => $l['nama'], 'label' => $l['label'], 'provinsi' => $l['provinsi']];
    }
    $lokasiOpsi = array_values($lokasiOpsi);
    usort($lokasiOpsi, function ($a, $b) { return strcmp($a['provinsi'], $b['provinsi']) ?: strcasecmp($a['label'], $b['label']); });
    $lokasiValid = array_column(array_filter($lokasiOpsi, function ($l) use ($provinsi) {
      return $provinsi === '' || $l['provinsi'] === $provinsi;
    }), 'value');
    if ($desa !== '' && !in_array($desa, $lokasiValid, true)) $desa = '';

    $dasarLokasi = $saringDasar(['provinsi' => $provinsi, 'desa' => $desa, 'q' => '', 'tahun' => '']);
    $tahunSet = [];
    $hargaSet = [];
    foreach ($dasarLokasi as $p) {
      foreach (array_keys($p['riwayat']) as $y) $tahunSet[(string) $y] = true;
      if ($p['tahunPesan']) $tahunSet[$p['tahunPesan']] = true;
      if ($p['harga'] > 0) $hargaSet[$p['harga']] = true;
    }
    $tahunOpsi = array_map('strval', array_keys($tahunSet));
    rsort($tahunOpsi);
    $hargaOpsi = array_keys($hargaSet);
    sort($hargaOpsi);

    $tahun = in_array($ambil('tahun'), $tahunOpsi, true) ? $ambil('tahun') : '';
    $bulan = ($tahun !== '' && preg_match('/^(0[1-9]|1[0-2])$/', $ambil('bulan'))) ? $ambil('bulan') : '';
    $harga = in_array((int) $ambil('harga'), $hargaOpsi, true) ? (int) $ambil('harga') : 0;

    $tersaring = array_values(array_filter(
      $saringDasar(['provinsi' => $provinsi, 'desa' => $desa, 'q' => $q, 'tahun' => $tahun]),
      function ($p) use ($harga, $pemilik, $tahun, $bulan, $tanggalAktivitas) {
        if ($harga && $p['harga'] !== $harga) return false;
        if ($pemilik === 'mitra' && $p['t']->mitra_id === null) return false;
        if ($pemilik === 'individu' && $p['t']->mitra_id !== null) return false;
        if ($bulan !== '' && strpos((string) $tanggalAktivitas($p), "{$tahun}-{$bulan}") !== 0) return false;
        return true;
      }
    ));

    $hitung = function ($k) use ($tersaring) {
      return count(array_filter($tersaring, function ($p) use ($k) { return $p['statusKey'] === $k; }));
    };
    $jumlah = [
      'semua' => count($tersaring),
      'diadopsi' => $hitung('ADOPTED'),
      'tersedia' => $hitung('AVAILABLE'),
      'dipesan' => $hitung('RESERVED'),
    ];

    $baris = $tab !== '' ? array_values(array_filter($tersaring, function ($p) use ($tab, $petaTab) {
      return $p['statusKey'] === $petaTab[$tab];
    })) : $tersaring;

    $kode = function ($a, $b) { return strnatcasecmp((string) $a['t']->idpohon, (string) $b['t']->idpohon); };
    usort($baris, function ($a, $b) use ($urut, $kode, $tanggalAktivitas) {
      if ($urut === 'kode') return $kode($a, $b);
      if ($urut === 'harga-tinggi') return ($b['harga'] <=> $a['harga']) ?: $kode($a, $b);
      if ($urut === 'harga-rendah') return ($a['harga'] <=> $b['harga']) ?: $kode($a, $b);
      $ta = $tanggalAktivitas($a);
      $tb = $tanggalAktivitas($b);
      if ($ta && $tb && $ta !== $tb) return $urut === 'terlama' ? strcmp($ta, $tb) : strcmp($tb, $ta);
      if ($ta && !$tb) return -1;
      if (!$ta && $tb) return 1;
      return $kode($a, $b);
    });

    $label = [
      'AVAILABLE' => 'Tersedia', 'RESERVED' => 'Dipesan', 'ADOPTED' => 'Teradopsi',
      'FROZEN' => 'Pohon Sedang Dibekukan', 'RESERVED_ADMIN' => 'Dipesan Admin', 'MITRA' => 'Dipesan Mitra',
    ];
    // Label tampilan seperti tampilanStatusTree web: mitra > dipesan admin > beku > status.
    $tampilan = function ($p, $status) {
      $t = $p['t'];
      if ($t->mitra_id !== null) return 'MITRA';
      if ((int) $t->reserved_admin === 1) return 'RESERVED_ADMIN';
      if (strtolower((string) $t->beku) === 'yes') return 'FROZEN';
      return $status;
    };

    $total = count($baris);
    $totalHal = max(1, (int) ceil($total / $perPage));
    $page = min($page, $totalHal);
    $data = [];
    foreach (array_slice($baris, ($page - 1) * $perPage, $perPage) as $p) {
      $t = $p['t'];
      $tgl = $tanggalAktivitas($p);
      $tampil = $p['statusSekarang'] !== null ? 'ADOPTED' : $tampilan($p, $p['status']);
      $sekarang = $p['statusSekarang'] !== null ? $tampilan($p, $p['statusSekarang'] === 'ADOPTED' ? 'ADOPTED' : ($p['statusSekarang'] === 'RESERVED' ? 'RESERVED' : 'AVAILABLE')) : null;
      $orang = $p['status'] === 'ADOPTED' ? $p['pengasuh']
        : (trim((string) $t->reserved_name) !== '' ? trim((string) $t->reserved_name) : ($p['status'] === 'RESERVED' ? $p['pengasuh'] : ''));
      if (in_array($orang, ['-', '0'], true)) $orang = '';
      $data[] = [
        'id' => (int) $t->id,
        'idpohon' => $t->idpohon,
        'localname' => $t->localname,
        'species' => $t->species,
        'foto_pohon' => $t->foto_pohon,
        'lokasi' => $p['lok']['label'],
        'provinsi' => $p['lok']['provinsi'],
        'harga' => $p['harga'],
        'status_key' => $tampil,
        'status_label' => $label[$tampil] ?? $tampil,
        'status_sekarang' => ($sekarang !== null && $sekarang !== 'ADOPTED') ? ($label[$sekarang] ?? $sekarang) : null,
        'orang' => $orang,
        'mitra_nama' => $t->mitra_nama,
        'tanggal' => $tgl,
        'jenis_tanggal' => $tgl ? (($p['status'] === 'ADOPTED' && $tgl === $p['tglA']) ? 'adopsi' : 'pesan') : null,
      ];
    }

    return response()->json([
      'data' => $data,
      'total' => $total,
      'page' => $page,
      'per_page' => $perPage,
      'total_halaman' => $totalHal,
      'jumlah' => $jumlah,
      'filter' => [
        'status' => $tab, 'provinsi' => $provinsi, 'desa' => $desa, 'tahun' => $tahun, 'bulan' => $bulan,
        'pemilik' => $pemilik, 'harga' => $harga ?: '', 'q' => $ambil('q'), 'urut' => $urut,
      ],
      'opsi' => [
        'provinsi' => $provinsiOpsi,
        'lokasi' => $lokasiOpsi,
        'tahun' => $tahunOpsi,
        'harga' => $hargaOpsi,
        'urut' => array_map(function ($v, $l) { return ['value' => $v, 'label' => $l]; }, array_keys($urutOpsi), array_values($urutOpsi)),
      ],
    ]);
  }

  public function pohonmapall(Request $request){
    $this->bukaBekuKedaluwarsa();

    // Mode paginasi (halaman admin Kelola Pohon): bila parameter `page` ada,
    // kembalikan { data, total } dengan filter server-side agar tidak mengirim
    // ribuan baris. Tanpa parameter → perilaku lama (array penuh) untuk
    // pemakai lain (peta, dsb).
    $halaman = (int) $request->query('page', 0);
    if ($halaman > 0) {
      $perPage = min(200, max(1, (int) $request->query('per_page', 50)));
      $q = trim((string) $request->query('q', ''));
      $desa = trim((string) $request->query('desa', ''));
      $status = strtoupper(trim((string) $request->query('status', '')));
      $unggulan = (string) $request->query('unggulan', '');
      $sort = trim((string) $request->query('sort', ''));
      $dir = strtolower(trim((string) $request->query('dir', 'desc'))) === 'asc' ? 'asc' : 'desc';

      $query = Pohon::query();
      if ($desa !== '') $query->where('desa', $desa);
      if ($q !== '') {
        $query->where(function ($w) use ($q) {
          $w->where('idpohon', 'like', "%{$q}%")
            ->orWhere('localname', 'like', "%{$q}%")
            ->orWhere('species', 'like', "%{$q}%");
        });
      }
      if ($unggulan === '1') {
        $query->where('highlight', 1);
      } elseif ($unggulan === '0') {
        $query->where(function ($w) {
          $w->where('highlight', '!=', 1)->orWhereNull('highlight');
        });
      }
      // Status efektif — sesuai hitungan tabel admin: reserved_admin menang
      // atas beku, beku menang atas adopted.
      switch ($status) {
        case 'RESERVED_ADMIN': $query->where('reserved_admin', 1); break;
        case 'FROZEN':         $query->where('reserved_admin', 0)->where('beku', 'yes'); break;
        case 'AVAILABLE':      $query->where('reserved_admin', 0)->where('beku', '!=', 'yes')->where('adopted', 'available')->whereNull('mitra_id'); break;
        case 'RESERVED':       $query->where('reserved_admin', 0)->where('beku', '!=', 'yes')->where('adopted', 'reserved')->whereNull('mitra_id'); break;
        case 'ADOPTED':        $query->where('reserved_admin', 0)->where('beku', '!=', 'yes')->where('adopted', 'adopted'); break;
        case 'MITRA':          $query->whereNotNull('mitra_id'); break;
      }
      if ($sort === 'tinggi') {
        // pohon tanpa data tinggi selalu di urutan bawah (perilaku tabel admin)
        $query->orderByRaw("(tinggi IS NULL OR tinggi = 0) ASC, tinggi {$dir}");
      }

      $total = (clone $query)->count();
      $rows = $query->forPage($halaman, $perPage)->get();
      $items = array();
      foreach ($rows as $k) $items[] = $this->pohonBaris($k);
      return response()->json(['data' => $items, 'total' => $total]);
    }

    //$data=Pohon::where([['highlight',2],['adopted','available']])->get();
    $data=Pohon::all();
    if(count($data)>0){
      $items = array();
      foreach ($data as $k) {
        $items[] = $this->pohonBaris($k);
      }
      return response()->json($items);
    }else {
      $items = array();
      array_push($items);
      return response()->json($items);
    }
}

  



  // ===================== Integrasi website =====================
  // Satu pohon lengkap berdasarkan kode (halaman detail & admin web).
  public function pohonbykode(Request $request){
    $this->bukaBekuKedaluwarsa();
    $p = Pohon::where('idpohon', $request->input('idpohon'))->first();
    if (!$p) {
      return response()->json(null, 404);
    }
    return response()->json($p);
  }

  // Riwayat adopsi satu pohon by kode (halaman detail publik web): siapa
  // pengasuh + masa adopsi (tgl_adopt s.d. tgl_exp). Baris batal/expire sudah
  // terhapus dari data_adopsi, jadi sisa = adopsi berjalan/lampau. Legacy
  // 2015-2023 sering tanpa tgl_exp → selesai dihitung tgl_adopt + dur tahun.
  public function riwayatpohon(Request $request){
    $kode = trim((string) $request->input('idpohon'));
    if ($kode === '') {
      return response()->json([], 400);
    }
    $rows = Dataadopsi::leftJoin('member', 'member.id', '=', 'data_adopsi.pengasuh')
      ->where('data_adopsi.idpohon', $kode)
      ->orderByDesc('data_adopsi.tgl_adopt')
      ->orderByDesc('data_adopsi.id')
      ->get([
        'data_adopsi.id', 'data_adopsi.tgl_adopt', 'data_adopsi.tgl_exp',
        'data_adopsi.dur', 'data_adopsi.nama', 'data_adopsi.invoice',
        'member.name as pengasuh_nama',
      ]);
    // Foto tagging per siklus adopsi (scope idadopsi) — tombol "Foto Tagging"
    // per kartu riwayat di detail pohon. Foto legacy tanpa idadopsi tidak
    // menempel ke kartu mana pun.
    $fotoPerAdopsi = [];
    if ($rows->isNotEmpty()) {
      Fototaging::whereIn('idadopsi', $rows->pluck('id')->all())
        ->orderBy('id')
        ->get(['id', 'idadopsi', 'urlGambar', 'tanggal'])
        ->each(function ($f) use (&$fotoPerAdopsi) {
          $fotoPerAdopsi[$f->idadopsi][] = [
            'id' => $f->id,
            'url' => $f->urlGambar,
            'tanggal' => $f->tanggal !== null ? (string) $f->tanggal : null,
          ];
        });
    }
    $hasil = $rows->map(function ($r) use ($fotoPerAdopsi) {
      $selesai = $r->tgl_exp;
      if (!$selesai && $r->tgl_adopt && $r->dur) {
        $selesai = date('Y-m-d', strtotime("+$r->dur year", strtotime($r->tgl_adopt)));
      }
      $hadiah = trim((string) $r->nama);
      $pengasuhNama = trim((string) $r->pengasuh_nama);
      // data_adopsi.nama = nama penerima sertifikat — selalu terisi juga
      // pada adopsi mandiri, jadi hanya tampil sebagai hadiah bila beda
      // dari nama member pengasuh.
      $untuk = ($hadiah !== '' && $pengasuhNama !== '' && strcasecmp($hadiah, $pengasuhNama) !== 0)
        ? $hadiah
        : null;
      return [
        'id' => $r->id,
        'nama' => $pengasuhNama !== ''
          ? $r->pengasuh_nama
          : ($hadiah !== '' ? $hadiah : '-'),
        'hadiah' => $untuk,
        'tgl_adopt' => $r->tgl_adopt,
        'tgl_exp' => $selesai,
        'dur' => (int) $r->dur,
        'invoice' => (string) $r->invoice,
        'aktif' => $selesai ? (string) $selesai >= date('Y-m-d') : false,
        'foto' => $fotoPerAdopsi[$r->id] ?? [],
      ];
    });
    return response()->json($hasil);
  }

  // Pesan "Message and Impression" sertifikat — donatur (pemilik adopsi)
  // menambah/mengubah sendiri setelah sertifikat terbit. Satu certnum
  // menutup satu invoice → memo disamakan ke semua baris invoice itu.
  public function updatememosertifikat(Request $request){
    $certnum = trim((string) $request->input('certnum'));
    $id = (int) $request->input('id');
    $memo = mb_substr(trim((string) $request->input('memo')), 0, 255);
    if ($certnum === '' || $id <= 0) {
      return response()->json(['value' => '400', 'pesan' => 'Data tidak lengkap']);
    }
    $pengasuh = Dataadopsi::where('certnum', $certnum)->distinct()->pluck('pengasuh')->all();
    if (count($pengasuh) !== 1 || (int) $pengasuh[0] !== $id) {
      return response()->json(['value' => '403', 'pesan' => 'Bukan sertifikat Anda']);
    }
    Dataadopsi::where('certnum', $certnum)->update(['memo' => $memo]);
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  // Nama yang tercetak di sertifikat: override nama_sertifikat bila terisi,
  // selain itu data_adopsi.nama. Dipakai semua jalur baca sisi pengadopsi.
  private function namaSertifikat($row): string {
    $override = trim((string) ($row->nama_sertifikat ?? ''));
    return $override !== '' ? $override : trim((string) ($row->nama ?? ''));
  }

  // Revisi nama penerima sertifikat oleh pengadopsi sendiri (khusus adopsi
  // hadiah, gfrom=1). Sebelum pohon masuk antrian tagging (proses < 2) nama
  // ditulis ke data_adopsi.nama → papan tagging & sertifikat ikut berubah.
  // Setelah masuk antrian (proses >= 2) nama tagging dikunci; revisi hanya
  // menulis nama_sertifikat sehingga papan/BTOR/aplikasi petugas tetap
  // memakai nama lama, sedangkan sertifikat memakai nama baru.
  public function updatenamahadiah(Request $request){
    $id = (int) $request->input('id');
    $certnum = trim((string) $request->input('certnum'));
    $nama = mb_substr(trim((string) $request->input('nama')), 0, 255);
    if ($id <= 0 || $certnum === '') {
      return response()->json(['value' => '400', 'pesan' => 'Data tidak lengkap'], 400);
    }
    if ($nama === '') {
      return response()->json(['value' => '400', 'pesan' => 'Nama penerima wajib diisi'], 400);
    }

    $rows = Dataadopsi::where('certnum', $certnum)->get();
    if ($rows->isEmpty()) {
      return response()->json(['value' => '404', 'pesan' => 'Sertifikat tidak ditemukan'], 404);
    }
    foreach ($rows as $r) {
      if ((int) $r->pengasuh !== $id) {
        return response()->json(['value' => '403', 'pesan' => 'Bukan sertifikat Anda'], 403);
      }
    }

    // Hanya adopsi hadiah. Fallback data lama: nama penerima berbeda dari
    // nama akun pengadopsi (order lama belum punya gfrom).
    $member = Member::find($id);
    $namaMember = $member ? trim((string) $member->name) : '';
    $hadiah = false;
    foreach ($rows as $r) {
      $namaTagging = trim((string) $r->nama);
      if ((int) $r->gfrom === 1
          || ($namaMember !== '' && $namaTagging !== '' && $namaTagging !== $namaMember)) {
        $hadiah = true;
        break;
      }
    }
    if (!$hadiah) {
      return response()->json([
        'value' => '403',
        'pesan' => 'Hanya nama penerima pada adopsi hadiah yang dapat diubah',
      ], 403);
    }

    // Antrian tagging dimulai saat petugas mengajukan proses (proses=2,
    // termasuk saat masih menunggu acc admin) hingga selesai (proses=3).
    $terkunci = false;
    foreach ($rows as $r) {
      if ((int) $r->proses >= 2) { $terkunci = true; break; }
    }

    foreach ($rows as $r) {
      if ($terkunci) {
        $r->nama_sertifikat = $nama;
      } else {
        $r->nama = $nama;
        $r->nama_sertifikat = null; // sertifikat mengikuti nama tagging
      }
      $r->save();
    }

    return response()->json([
      'value' => '200',
      'terkunci' => $terkunci,
      'pesan' => $terkunci
        ? 'Nama pada tagging sudah terkunci — nama di sertifikat berhasil diperbarui.'
        : 'Nama penerima berhasil diperbarui.',
    ]);
  }

  // Nama penerima efektif di sertifikat (nama_sertifikat menang bila terisi).
  private function namaSertifikatEfektif($r){
    $ns = trim((string) ($r->nama_sertifikat ?? ''));
    return $ns !== '' ? $ns : trim((string) $r->nama);
  }

  // Satu certnum = satu penerima. Bila baris-baris ini (satu penerima) kini
  // beda penerima dari baris lain yang bernomor sama (nama diubah setelah
  // nomor terbit), beri baris-baris ini SATU nomor baru berkode & tahun
  // sama. Mengembalikan certnum akhir.
  private function pisahkanCertnumBila($rows){
    $rows = collect(is_iterable($rows) ? $rows : [$rows])->values();
    if ($rows->isEmpty()) return '';
    $certnum = trim((string) $rows->first()->certnum);
    if ($certnum === '') return $certnum;
    $ids = $rows->pluck('id')->all();
    $lain = Dataadopsi::where('certnum', $certnum)->whereNotIn('id', $ids)->get();
    if ($lain->isEmpty()) return $certnum;
    $namaSaya = mb_strtolower($this->namaSertifikatEfektif($rows->first()));
    $beda = $lain->contains(function ($r) use ($namaSaya) {
      return mb_strtolower($this->namaSertifikatEfektif($r)) !== $namaSaya;
    });
    if (!$beda) return $certnum;
    $bagian = explode('/', $certnum);
    if (count($bagian) < 3) return $certnum;
    $tahun = array_pop($bagian);
    array_shift($bagian);
    $kode = implode('/', $bagian);
    $terkunci = DB::statement('SELECT GET_LOCK(?, 5)', ['isi_certnum']);
    try {
      $baru = sprintf('%03d/%s/%s', $this->urutCertnum($kode, $tahun), $kode, $tahun);
      Dataadopsi::whereIn('id', $ids)->update(['certnum' => $baru]);
    } finally {
      if ($terkunci) DB::statement('SELECT RELEASE_LOCK(?)', ['isi_certnum']);
    }
    return $baru;
  }

  // Edit nama & email pengadopsi oleh akun mitra. `ids` = baris data_adopsi
  // satu sertifikat (dipisah koma); semuanya harus milik mitra akun ini dan
  // bernomor sertifikat sama. Belum masuk antrian tagging (proses < 2): nama
  // tagging ikut diubah → papan & sertifikat berubah. Sudah masuk antrian:
  // papan dikunci, hanya nama di sertifikat (nama_sertifikat) yang berubah.
  public function mitraeditpengadopsi(Request $request){
    $m = Member::find((int) $request->input('idmember'));
    if (!$m || !(int)($m->mitra_id ?? 0)) {
      return response()->json(['value' => '403', 'pesan' => 'Akun bukan mitra'], 403);
    }
    $ids = collect(explode(',', (string) $request->input('ids', $request->input('id'))))
      ->map(fn ($v) => (int) trim($v))->filter(fn ($v) => $v > 0)->unique()->values();
    if ($ids->isEmpty() || $ids->count() > 500) {
      return response()->json(['value' => '400', 'pesan' => 'Data adopsi tidak valid'], 400);
    }
    $rows = Dataadopsi::whereIn('id', $ids)->get();
    if ($rows->count() !== $ids->count()
        || $rows->contains(fn ($r) => (int) $r->mitra_id !== (int) $m->mitra_id)) {
      return response()->json(['value' => '404', 'pesan' => 'Data adopsi tidak ditemukan'], 404);
    }
    if ($rows->pluck('certnum')->map(fn ($c) => trim((string) $c))->unique()->count() > 1) {
      return response()->json(['value' => '400', 'pesan' => 'Baris yang diedit harus satu sertifikat'], 400);
    }
    $nama = mb_substr(trim((string) $request->input('nama')), 0, 255);
    if ($nama === '') {
      return response()->json(['value' => '400', 'pesan' => 'Nama pengadopsi wajib diisi'], 400);
    }
    $email = trim((string) $request->input('email'));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      return response()->json(['value' => '400', 'pesan' => 'Format email tidak valid'], 400);
    }

    $terkunci = $rows->contains(fn ($r) => (int) $r->proses >= 2);
    $certLama = trim((string) $rows->first()->certnum);
    DB::transaction(function () use ($rows, $terkunci, $nama, $email) {
      foreach ($rows as $r) {
        if ($terkunci) {
          $r->nama_sertifikat = $nama;
        } else {
          $r->nama = $nama;
          $r->nama_sertifikat = null;
        }
        if ($email !== '') $r->email = mb_substr($email, 0, 255);
        $r->save();
      }
    });
    $certnum = $this->pisahkanCertnumBila($rows);

    return response()->json([
      'value' => '200',
      'terkunci' => $terkunci,
      'certnum' => $certnum,
      'certnum_baru' => $certnum !== $certLama,
      'pesan' => $terkunci
        ? 'Pohon sudah masuk proses tagging — nama di papan tetap, nama di sertifikat berhasil diperbarui.'
        : 'Data pengadopsi berhasil diperbarui.',
    ]);
  }

  // Data sertifikat adopsi publik by certnum (halaman /sertifikat web).
  // Satu certnum menutup satu invoice (bisa >1 pohon) → jml_pohon dihitung
  // dari baris data_adopsi ber-certnum sama (lebih akurat daripada
  // confirmation.jml_pohon utk data lama). Fallback nama via member utk
  // baris lama yang kolom nama-nya kosong.
  public function sertifikatpublik($certnum){
    $da = $this->dataSertifikat($certnum);
    if (!$da) {
      return response()->json(null, 404);
    }
    return response()->json($da);
  }

  // Data sertifikat per certnum — dipakai bersama sertifikatpublik (web) dan
  // kirimemailsertifikat (hadiah). JANGAN ubah bentuk data: cert-check.mjs
  // terkalibrasi ke response sertifikatpublik.
  private function dataSertifikat($certnum){
    // data_adopsi.desa bisa berisi nama ("Batu Raja") atau label/slug desa
    // ("baturajar") — cocokkan keduanya, utamakan baris yang cocok nama.
    $da = Dataadopsi::join('desa', function ($j) {
        $j->on('desa.nama', '=', 'data_adopsi.desa')
          ->orOn('desa.label', '=', 'data_adopsi.desa');
      })
      ->join('data_pohon', 'data_pohon.idpohon', '=', 'data_adopsi.idpohon')
      ->where('data_adopsi.certnum', $certnum)
      ->orderByRaw('desa.nama = data_adopsi.desa DESC')
      ->first(['data_adopsi.*', 'desa.provinsi', 'desa.kabupaten', 'desa.kecamatan',
        'desa.label AS desa_label', 'desa.nama AS desa_nama_master',
        // Skema/institusi dari master data lokasi ("Customary Forest/HA",
        // "Village Forest", dst.) — mengikuti input admin, dipakai di baris
        // lokasi sertifikat menggantikan teks tetap "Village Forest".
        'desa.skema AS desa_skema',
        'data_pohon.localname', 'data_pohon.species', 'data_pohon.foto_pohon']);
    if (!$da || trim((string)$da->certnum) === '') {
      return null;
    }
    // Nama tampil desa: bila data adopsi menyimpan label/slug ("baturajar"),
    // pakai nama master ("Batu Raja") supaya sertifikat tidak menampilkan slug.
    if ((string)$da->desa_label === (string)$da->desa && trim((string)$da->desa_nama_master) !== '') {
      $da->desa_label = $da->desa_nama_master;
    }
    unset($da->desa_nama_master);
    $da->jml_pohon = Dataadopsi::where('certnum', $certnum)->count();
    // Kepemilikan halaman "Bagikan" & sertifikat (mitra = pembayar). Adopsi
    // mitra menulis pengasuh=0 → pemilik ditentukan lewat confirmation.
    $konf = Confirmasi::where('invoice', $da->invoice)->first();
    $da->invoice_idpengasuh = $konf ? (int)$konf->idpengasuh : 0;
    $da->invoice_methode = $konf ? (string)$konf->methode : '';
    $m = Member::find($da->pengasuh);
    $da->nama_pengasuh = $m ? trim((string) $m->name) : '';
    $nama = $this->namaSertifikat($da);
    if ($nama === '' || $nama === '-') {
      $da->nama = $da->nama_pengasuh !== '' ? $da->nama_pengasuh : $nama;
    } else {
      $da->nama = $nama;
    }
    // Status kunci nama tagging untuk form revisi di halaman sertifikat:
    // begitu ada pohon di sertifikat ini yang masuk antrian tagging, nama
    // pada papan tagging tidak boleh berubah lagi.
    $da->nama_terkunci = Dataadopsi::where('certnum', $certnum)
      ->where('proses', '>=', 2)->exists();
    // Daftar pohon per invoice untuk blok bawah sertifikat (jenis + Ø +
    // tonase per batang). idpohon tidak unik → groupBy kolom terpilih agar
    // aman di ONLY_FULL_GROUP_BY.
    $da->pohon_list = Dataadopsi::join('data_pohon', 'data_pohon.idpohon', '=', 'data_adopsi.idpohon')
      ->where('data_adopsi.certnum', $certnum)
      ->groupBy('data_pohon.idpohon', 'data_pohon.localname', 'data_pohon.species', 'data_pohon.diameter')
      ->orderBy('data_pohon.idpohon')
      ->get(['data_pohon.idpohon', 'data_pohon.localname', 'data_pohon.species', 'data_pohon.diameter'])
      ->map(function ($p) {
        return [
          'idpohon' => $p->idpohon,
          'localname' => $p->localname,
          'species' => $p->species,
          'diameter' => (int) $p->diameter,
          'tonase' => $this->tonaseDariDiameter($p->diameter),
        ];
      })->values();
    return $da;
  }

  // Kirim email "sertifikat hadiah" ke penerima adopsi hadiah (dipicu donatur
  // dari halaman order web). SMTP belum dikonfigurasi → balas fail-soft.
  public function kirimemailsertifikat(Request $request){
    $certnum = trim((string)$request->input('certnum'));
    $toEmail = trim((string)$request->input('to_email'));
    $toName = trim((string)$request->input('to_name'));
    $link = trim((string)$request->input('link'));

    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
      return response()->json([
        'value' => '400',
        'pesan' => 'Alamat email penerima tidak valid',
      ]);
    }
    if (!preg_match('#^https?://#i', $link) || !str_contains($link, '/sertifikat/')) {
      return response()->json([
        'value' => '400',
        'pesan' => 'Tautan sertifikat tidak valid',
      ]);
    }

    $da = $this->dataSertifikat($certnum);
    if (!$da) {
      return response()->json([
        'value' => '404',
        'pesan' => 'Sertifikat tidak ditemukan',
      ]);
    }

    $pengasuh = Member::find($da->pengasuh);
    $fromName = $pengasuh ? $pengasuh->name : 'Seseorang';
    if ($toName === '') $toName = $da->nama;

    // Label ringkas pohon hadiah utk isi email, mis. "2 pohon: Meranti, Jambu".
    $localnames = collect($da->pohon_list)->pluck('localname')->filter()->unique()->values();
    $pohonLabel = $da->jml_pohon . ' pohon' . ($localnames->isNotEmpty() ? ': ' . $localnames->implode(', ') : '');

    try {
      Mail::to($toEmail)->send(new SertifikatHadiah($toName, $fromName, $pohonLabel, $link));
      return response()->json([
        'value' => '200',
        'pesan' => 'Terkirim',
      ]);
    } catch (\Throwable $e) {
      Log::error('kirimemailsertifikat: gagal kirim ke ' . $toEmail . ' — ' . $e->getMessage());
      return response()->json([
        'value' => '500',
        'pesan' => 'Email gagal terkirim — SMTP belum dikonfigurasi, hubungi admin',
      ]);
    }
  }

  // Estimasi biomassa (ton) dari diameter (cm) — Brown 1997, massa jenis
  // kayu tropika rata-rata 0.6. Sama dengan accessor Pohon::tonase.
  private function tonaseDariDiameter($diameterCm) {
    $d = (float) $diameterCm;
    if ($d <= 0) return null;
    return round(0.11 * 0.6 * pow($d, 2.53) / 1000, 1);
  }

  // Total dana adopsi terkumpul: order terverifikasi + riwayat lama
  // (data_adopsi 2015-2023 hasil import tak punya baris confirmation).
  private function totalDanaTerkumpul($tahun = null){
    return (int) DB::table('data_adopsi as a')
      ->leftJoin('confirmation as c', 'c.invoice', '=', 'a.invoice')
      ->where(function ($q) { $q->whereNull('c.id')->orWhere('c.confirmation', 'yes'); })
      ->when($tahun, function ($q) use ($tahun) { $q->whereYear('a.tgl_adopt', $tahun); })
      ->sum('a.price');
  }

  // Total donasi terverifikasi untuk halaman transparansi keuangan web.
  // ?tahun=YYYY → total dana + jumlah pohon teradopsi tahun itu (ringkasan admin).
  public function totaldonasi(Request $request){
    $tahun = (int) $request->input('tahun');
    if ($tahun < 2000) {
      return response()->json([
        'total' => $this->totalDanaTerkumpul(),
      ]);
    }
    return response()->json([
      'total' => $this->totalDanaTerkumpul($tahun),
      'pohon' => DB::table('data_adopsi as a')
        ->leftJoin('confirmation as c', 'c.invoice', '=', 'a.invoice')
        ->where(function ($q) { $q->whereNull('c.id')->orWhere('c.confirmation', 'yes'); })
        ->whereYear('a.tgl_adopt', $tahun)
        ->count(),
    ]);
  }

  // Tambah pohon baru dari form admin web. Kolom NOT NULL tanpa default
  // diisi nilai kosong agar insert tidak gagal.
  public function tambahpohon(Request $request){
    $idpohon = trim((string)$request->input('idpohon'));
    $localname = trim((string)$request->input('localname'));
    $desaNama = trim((string)$request->input('desa'));
    $harga = (int)$request->input('harga');
    if ($idpohon === '' || $localname === '' || $desaNama === '' || $harga <= 0) {
      return response()->json([
        'value' => '400',
        'pesan' => 'idpohon, localname, desa, dan harga wajib diisi',
      ], 400);
    }
    if (strlen($idpohon) > 7) {
      return response()->json([
        'value' => '400',
        'pesan' => 'Kode pohon maksimal 7 karakter',
      ], 400);
    }
    if (Pohon::where('idpohon', $idpohon)->exists()) {
      return response()->json([
        'value' => '409',
        'pesan' => 'Kode pohon sudah dipakai',
      ], 409);
    }
    if (!Desa::where('nama', $desaNama)->exists()) {
      return response()->json([
        'value' => '404',
        'pesan' => 'Desa tidak ditemukan',
      ], 404);
    }

    $p = new Pohon();
    $p->idpohon = $idpohon;
    $p->localname = $localname;
    $p->species = $request->input('species') ?? '';
    $p->family = $request->input('family') ?? '';
    $p->desa = $desaNama;
    $p->diameter = (int)($request->input('diameter') ?? 0);
    $p->tinggi = (int)($request->input('tinggi') ?? 0);
    $p->harga = $harga;
    $p->price = $harga;
    $p->cur = 'IDR';
    $p->adopted = 'available';
    $p->highlight = 2; // tampil di listing web/mobile
    $p->slope = '';
    $p->soil = '';
    $p->beku = 'no';
    $p->nama = '';
    $p->keterangan = '';
    $p->qrcode = '';
    [$fotoUrl, $fotoErr] = $this->prosesFotoPohon($request);
    if ($fotoErr) return $fotoErr;
    $p->foto_pohon = $fotoUrl ?? ($request->input('foto_pohon') ?? '');
    $p->save();

    return response()->json([
      'value' => '200',
      'pesan' => 'Success',
    ]);
  }


  public function addviewer(Request $request){
      $id=$request->id;
      $data=Blog::find($id);
      $viewersekarang=$data->viewer;
      $data->viewer=1+$viewersekarang;
      $data->update();
      return response()->json([
        'id' =>"success" ,
       
         ]);
  }


  public function blogfirst(Request $request){
   // $data=Blog::orderBy('id','DESC')->first();

     $data=Blog::join('member','blog.idmember','=','member.id')
      ->orderBy('id','DESC')
      ->first(['blog.*','member.name as nama']);

    if($data){
      return response()->json([
        'id' =>$data->id ,
        'name' => $data->name,
        'deskripsi' => $data->deskripsi,
        'viewer' => $data->viewer,
        'cover' => $data->cover ? $request->getSchemeAndHttpHost() . '/assets/' . $data->cover : '',
        'kategori' => $data->kategori,
        'nama' => $data->nama,
        'slug' => $data->slug,

         ]);
    }else{
          return response()->json([
            'id' =>"",
            'name' => "",
            'deskripsi' =>"",
            'viewer' => "",
            'cover' => "",
            'kategori' => "",
             ]);
    }

}


  public function blogbyfilter(Request $request){
      $data=Blog::join('member','blog.idmember','=','member.id')
      ->where('kategori',$request->kategori)
      ->get(['blog.*','member.name as nama']);
      if(count($data)>0){
        $items = array();
        foreach ($data as $k) {
          $b['id'] = $k->id;
          $b['name'] = $k->name;
          $b['deskripsi'] = $k->deskripsi;
          $b['viewer'] = $k->viewer;
          $b['cover'] = $k->cover ? $request->getSchemeAndHttpHost() . '/assets/' . $k->cover : '';
          $b['kategori'] = $k->kategori;
          $b['nama'] = $k->nama;
          $b['slug'] = $k->slug;
          $b['created_at'] = $k->created_at->format('d/M/Y h:m:s');
                  
          array_push($items, $b);
        }
        return response()->json($items);
      }else {
        $items = array();
        array_push($items);
        return response()->json($items);
      }
  }




  public function blog(Request $request){
      $data=Blog::join('member','blog.idmember','=','member.id')->get(['blog.*','member.name as nama']);
      if(count($data)>0){
        $items = array();
        foreach ($data as $k) {
          $b['id'] = $k->id;
          $b['name'] = $k->name;
          $b['deskripsi'] = $k->deskripsi;
          $b['viewer'] = $k->viewer;
          $b['cover'] = $k->cover ? $request->getSchemeAndHttpHost() . '/assets/' . $k->cover : '';
          $b['kategori'] = $k->kategori;
          $b['nama'] = $k->nama;
          $b['slug'] = $k->slug;
          $b['created_at'] = $k->created_at->format('d/M/Y h:m:s');
                  
          array_push($items, $b);
        }
        return response()->json($items);
      }else {
        $items = array();
        array_push($items);
        return response()->json($items);
      }
  }

  // Satu artikel by id/slug untuk halaman detail web (mobile mengirim konten
  // penuh via query params — web butuh endpoint sendiri). created_at
  // dikirim mentah Y-m-d H:i:s karena format 'd/M/Y h:m:s' di blog()/
  // blogbyfilter() rusak (m = nama bulan, bukan menit).
  public function blogbyid(Request $request){
      $k = Blog::join('member','blog.idmember','=','member.id')
        ->when($request->filled('slug'), function ($q) use ($request) {
            $q->where('blog.slug', $request->slug);
        }, function ($q) use ($request) {
            $q->where('blog.id', $request->id);
        })
        ->first(['blog.*','member.name as nama']);
      if (!$k) {
          return response()->json(null, 404);
      }
      return response()->json([
        'id' => $k->id,
        'name' => $k->name,
        'deskripsi' => $k->deskripsi,
        'viewer' => $k->viewer,
        'cover' => $k->cover ? $request->getSchemeAndHttpHost() . '/assets/' . $k->cover : '',
        'kategori' => $k->kategori,
        'nama' => $k->nama,
        'slug' => $k->slug,
        'created_at' => $k->created_at ? $k->created_at->format('Y-m-d H:i:s') : null,
      ]);
  }

  // ===== CRUD blog untuk admin web (mobile tidak punya kelola blog) =====

  public function uploadcover(Request $request){
    if (!$request->hasFile('image')) {
      return response()->json(['value' => '400', 'pesan' => 'File image wajib diisi'], 400);
    }
    $file = $request->file('image');
    $ext = strtolower($file->getClientOriginalExtension());
    $allowed = ['jpg', 'jpeg', 'png', 'webp'];
    if (!in_array($ext, $allowed)) {
      return response()->json(['value' => '400', 'pesan' => 'Ekstensi harus jpg/jpeg/png/webp'], 400);
    }
    if ($file->getSize() > 2 * 1024 * 1024) {
      return response()->json(['value' => '400', 'pesan' => 'Ukuran maksimal 2MB'], 400);
    }
    // Cover blog diserved dari public/assets/{cover} — simpan filename polos
    // agar blog()/blogbyid() lama tetap bisa mem-prefix /assets/.
    $destinationPath = base_path('public/assets');
    if (!file_exists($destinationPath)) {
      mkdir($destinationPath, 0775, true);
    }
    $name = 'cover_' . time() . '_' . substr(md5($file->getClientOriginalName() . microtime()), 0, 6) . '.' . $ext;
    $file->move($destinationPath, $name);
    return response()->json(['value' => '200', 'pesan' => 'Success', 'cover' => $name]);
  }

  // ===== Desain tagging global untuk pengadopsi biasa (admin) =====
  public function taggingtemplatelist(){
    return response()->json(DB::table('tagging_templates')->orderByDesc('id')->get());
  }

  public function taggingtemplateaktif(){
    $row = DB::table('tagging_templates')->where('aktif', 1)->orderByDesc('id')->first();
    return response()->json($row ?: null);
  }

  private function cekAdminKeyTagging(Request $request){
    $k = env('ADMIN_API_KEY', '');
    return $k !== '' && hash_equals($k, (string)$request->header('X-Admin-Key', ''));
  }

  public function uploadtaggingtemplate(Request $request){
    if (!$this->cekAdminKeyTagging($request)) {
      return response()->json(['value' => '403', 'pesan' => 'Forbidden'], 403);
    }
    if (!$request->hasFile('image')) {
      return response()->json(['value' => '400', 'pesan' => 'File gambar wajib diisi'], 400);
    }
    $file = $request->file('image');
    $ext = strtolower($file->getClientOriginalExtension());
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
      return response()->json(['value' => '400', 'pesan' => 'Ekstensi harus jpg/jpeg/png/webp'], 400);
    }
    if ($file->getSize() > 2 * 1024 * 1024) {
      return response()->json(['value' => '400', 'pesan' => 'Ukuran maksimal 2MB'], 400);
    }
    $namaFile = 'tagtemplate_' . time() . '_' . substr(md5($file->getClientOriginalName() . microtime()), 0, 6) . '.' . $ext;
    $dest = base_path('public/assets');
    if (!file_exists($dest)) mkdir($dest, 0775, true);
    $file->move($dest, $namaFile);
    $id = DB::table('tagging_templates')->insertGetId([
      'nama' => trim((string)$request->input('nama', '')) ?: ('Desain ' . date('Y-m-d H:i')),
      'file' => $namaFile,
      'aktif' => 0,
      'created_at' => now(),
      'updated_at' => now(),
    ]);
    return response()->json(['value' => '200', 'pesan' => 'Desain tagging tersimpan.', 'id' => $id, 'file' => $namaFile]);
  }

  public function aktifkantaggingtemplate(Request $request){
    if (!$this->cekAdminKeyTagging($request)) {
      return response()->json(['value' => '403', 'pesan' => 'Forbidden'], 403);
    }
    $id = (int)$request->input('id');
    if (!$id || !DB::table('tagging_templates')->where('id', $id)->exists()) {
      return response()->json(['value' => '404', 'pesan' => 'Desain tidak ditemukan'], 404);
    }
    DB::table('tagging_templates')->update(['aktif' => 0, 'updated_at' => now()]);
    DB::table('tagging_templates')->where('id', $id)->update(['aktif' => 1, 'updated_at' => now()]);
    return response()->json(['value' => '200', 'pesan' => 'Desain tagging diaktifkan.']);
  }

  public function hapustaggingtemplate(Request $request){
    if (!$this->cekAdminKeyTagging($request)) {
      return response()->json(['value' => '403', 'pesan' => 'Forbidden'], 403);
    }
    $id = (int)$request->input('id');
    $row = DB::table('tagging_templates')->where('id', $id)->first();
    if (!$row) {
      return response()->json(['value' => '404', 'pesan' => 'Desain tidak ditemukan'], 404);
    }
    DB::table('tagging_templates')->where('id', $id)->delete();
    $path = base_path('public/assets/' . $row->file);
    if (file_exists($path)) @unlink($path);
    if ((int)$row->aktif === 1) {
      $lain = DB::table('tagging_templates')->orderByDesc('id')->first();
      if ($lain) DB::table('tagging_templates')->where('id', $lain->id)->update(['aktif' => 1, 'updated_at' => now()]);
    }
    return response()->json(['value' => '200', 'pesan' => 'Desain tagging dihapus.']);
  }

  // ===== Landing page mitra: hero + FAQ (admin) =====
  public function mitralandingdetail(){
    $settings = DB::table('mitra_landing_settings')->pluck('value', 'key')->all();
    $faqs = DB::table('mitra_faqs')->where('aktif', 1)->orderBy('urutan')->orderBy('id')->get();
    return response()->json(['settings' => $settings, 'faqs' => $faqs]);
  }

  public function uploadmitrahero(Request $request){
    if (!$this->cekAdminKeyTagging($request)) {
      return response()->json(['value' => '403', 'pesan' => 'Forbidden'], 403);
    }
    if (!$request->hasFile('image')) {
      return response()->json(['value' => '400', 'pesan' => 'File gambar wajib diisi'], 400);
    }
    $file = $request->file('image');
    $ext = strtolower($file->getClientOriginalExtension());
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
      return response()->json(['value' => '400', 'pesan' => 'Ekstensi harus jpg/jpeg/png/webp'], 400);
    }
    if ($file->getSize() > 3 * 1024 * 1024) {
      return response()->json(['value' => '400', 'pesan' => 'Ukuran maksimal 3MB'], 400);
    }
    $nama = 'hero_mitra_' . time() . '_' . substr(md5($file->getClientOriginalName() . microtime()), 0, 6) . '.' . $ext;
    $dest = base_path('public/assets');
    if (!file_exists($dest)) mkdir($dest, 0775, true);
    $file->move($dest, $nama);
    DB::table('mitra_landing_settings')->updateOrInsert(
      ['key' => 'hero_image'],
      ['value' => $nama, 'created_at' => now(), 'updated_at' => now()]
    );
    return response()->json(['value' => '200', 'pesan' => 'Foto hero tersimpan.', 'file' => $nama]);
  }

  public function tambahmitrafb(Request $request){
    if (!$this->cekAdminKeyTagging($request)) {
      return response()->json(['value' => '403', 'pesan' => 'Forbidden'], 403);
    }
    $pertanyaanId = trim((string)$request->input('pertanyaan_id', ''));
    $jawabanId = trim((string)$request->input('jawaban_id', ''));
    if ($pertanyaanId === '' || $jawabanId === '') {
      return response()->json(['value' => '400', 'pesan' => 'Pertanyaan dan jawaban (ID) wajib diisi'], 400);
    }
    $id = DB::table('mitra_faqs')->insertGetId([
      'pertanyaan_id' => $pertanyaanId,
      'jawaban_id' => $jawabanId,
      'pertanyaan_en' => trim((string)$request->input('pertanyaan_en', '')),
      'jawaban_en' => trim((string)$request->input('jawaban_en', '')),
      'urutan' => (int)$request->input('urutan', 0),
      'aktif' => 1,
      'created_at' => now(),
      'updated_at' => now(),
    ]);
    return response()->json(['value' => '200', 'pesan' => 'FAQ ditambahkan.', 'id' => $id]);
  }

  public function editmitrafb(Request $request){
    if (!$this->cekAdminKeyTagging($request)) {
      return response()->json(['value' => '403', 'pesan' => 'Forbidden'], 403);
    }
    $id = (int)$request->input('id');
    if (!$id || !DB::table('mitra_faqs')->where('id', $id)->exists()) {
      return response()->json(['value' => '404', 'pesan' => 'FAQ tidak ditemukan'], 404);
    }
    DB::table('mitra_faqs')->where('id', $id)->update([
      'pertanyaan_id' => trim((string)$request->input('pertanyaan_id', '')),
      'jawaban_id' => trim((string)$request->input('jawaban_id', '')),
      'pertanyaan_en' => trim((string)$request->input('pertanyaan_en', '')),
      'jawaban_en' => trim((string)$request->input('jawaban_en', '')),
      'urutan' => (int)$request->input('urutan', 0),
      'updated_at' => now(),
    ]);
    return response()->json(['value' => '200', 'pesan' => 'FAQ diperbarui.']);
  }

  public function hapusmitrafb(Request $request){
    if (!$this->cekAdminKeyTagging($request)) {
      return response()->json(['value' => '403', 'pesan' => 'Forbidden'], 403);
    }
    $id = (int)$request->input('id');
    if (!$id) {
      return response()->json(['value' => '404', 'pesan' => 'FAQ tidak ditemukan'], 404);
    }
    DB::table('mitra_faqs')->where('id', $id)->delete();
    return response()->json(['value' => '200', 'pesan' => 'FAQ dihapus.']);
  }

  // ===== REST API untuk integrasi eksternal (token + scope) =====
  private function adminKeyValid(Request $request){
    $k=env('ADMIN_API_KEY', '');
    return $k !== '' && hash_equals($k, (string)$request->header('X-Admin-Key', ''));
  }

  public function apiKeyList(Request $request){
    if (!$this->adminKeyValid($request)) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $rows=DB::table('api_keys')->orderByDesc('id')->get([
      'id','nama','scopes','created_by','last_used_at','expires_at','revoked_at','created_at'
    ])->map(function($r){
      $r->scopes=json_decode((string)$r->scopes, true) ?: [];
      return $r;
    });
    return response()->json(['value'=>'200','data'=>$rows]);
  }

  public function apiKeyCreate(Request $request){
    if (!$this->adminKeyValid($request)) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $nama=trim((string)$request->input('nama'));
    if ($nama==='') return response()->json(['value'=>'400','pesan'=>'Nama API wajib diisi'], 400);
    $didakan=['adopsi','pemantauan','ringkasan','user'];
    $scopes=$request->input('scopes', []);
    if (!is_array($scopes)) $scopes=[$scopes];
    $scopes=array_values(array_unique(array_intersect($didakan, array_map('strval', $scopes))));
    if (count($scopes)===0) {
      return response()->json(['value'=>'400','pesan'=>'Pilih minimal satu scope'], 400);
    }
    $hari=(int)$request->input('expiry_days', 30);
    if (!in_array($hari, [0,7,30,90], true)) $hari=30;
    $token='pa_live_'.bin2hex(random_bytes(24));
    $id=DB::table('api_keys')->insertGetId([
      'nama'=>$nama,
      'token_hash'=>hash('sha256', $token),
      'scopes'=>json_encode($scopes),
      'created_by'=>(int)$request->input('iduser', 0) ?: null,
      'expires_at'=>$hari > 0 ? now()->addDays($hari) : null,
      'created_at'=>now(),
      'updated_at'=>now(),
    ]);
    return response()->json(['value'=>'200','id'=>$id,'token'=>$token,'scopes'=>$scopes,'expires_at'=>$hari > 0 ? now()->addDays($hari)->toDateTimeString() : null]);
  }

  public function apiKeyRevoke(Request $request){
    if (!$this->adminKeyValid($request)) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $id=(int)$request->input('id');
    if (!$id) return response()->json(['value'=>'400','pesan'=>'ID tidak valid'], 400);
    DB::table('api_keys')->where('id',$id)->update(['revoked_at'=>now(),'updated_at'=>now()]);
    return response()->json(['value'=>'200','pesan'=>'Token dicabut']);
  }

  private function integrasiAuth(Request $request, string $scope){
    $header=(string)$request->header('Authorization','');
    if (!preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
      return response()->json(['value'=>'401','pesan'=>'Bearer token wajib'], 401);
    }
    $hash=hash('sha256', trim($m[1]));
    $row=DB::table('api_keys')->where('token_hash',$hash)->whereNull('revoked_at')->first();
    if (!$row) return response()->json(['value'=>'401','pesan'=>'Token tidak valid'], 401);
    if ($row->expires_at && strtotime((string)$row->expires_at) <= time()) {
      return response()->json(['value'=>'401','pesan'=>'Token sudah kedaluwarsa'], 401);
    }
    $scopes=json_decode((string)$row->scopes, true) ?: [];
    if (!in_array($scope, $scopes, true)) {
      return response()->json(['value'=>'403','pesan'=>'Token tidak punya akses '.$scope], 403);
    }
    DB::table('api_keys')->where('id',$row->id)->update(['last_used_at'=>now()]);
    return null;
  }

  private function halaman(Request $request){
    $hal=max(1,(int)$request->input('page',1));
    $per=min(100,max(1,(int)$request->input('per_page',50)));
    return [$hal,$per,($hal-1)*$per];
  }

  public function integrasiAdopsi(Request $request){
    if ($e=$this->integrasiAuth($request,'adopsi')) return $e;
    [$hal,$per,$offset]=$this->halaman($request);
    $total=DB::table('data_adopsi')->count();
    $rows=DB::table('data_adopsi as a')
      ->leftJoin('member as m','m.id','=','a.pengasuh')
      ->orderByDesc('a.id')
      ->skip($offset)->take($per)
      ->get([
        'a.id','a.idpohon','a.desa','a.pengasuh','a.nama as nama_adopsi','a.email',
        'a.price','a.cur','a.tgl_adopt','a.certnum','a.dur','a.memo','a.proses',
        'a.invoice','a.tgl_exp','m.name as nama_member'
      ]);
    return response()->json(['value'=>'200','page'=>$hal,'per_page'=>$per,'total'=>$total,'data'=>$rows]);
  }

  public function integrasiPemantauan(Request $request){
    if ($e=$this->integrasiAuth($request,'pemantauan')) return $e;
    [$hal,$per,$offset]=$this->halaman($request);
    $total=DB::table('foto_tagging')->count();
    $rows=DB::table('foto_tagging as f')
      ->leftJoin('data_pohon as p','p.idpohon','=','f.idpohon')
      ->orderByDesc('f.id')
      ->skip($offset)->take($per)
      ->get([
        'f.id','f.idpohon','f.tanggal','f.foto','f.keterangan','f.idmember','f.caption',
        'f.idadopsi','f.urlGambar','p.localname','p.desa'
      ]);
    return response()->json(['value'=>'200','page'=>$hal,'per_page'=>$per,'total'=>$total,'data'=>$rows]);
  }

  public function integrasiRingkasan(Request $request){
    if ($e=$this->integrasiAuth($request,'ringkasan')) return $e;
    $tahun=(int)date('Y');
    $total=DB::table('data_adopsi as a')
      ->leftJoin('confirmation as c','c.invoice','=','a.invoice')
      ->where(function($q){ $q->whereNull('c.id')->orWhere('c.confirmation','yes'); })
      ->sum('a.price');
    $tahunIni=DB::table('data_adopsi as a')
      ->leftJoin('confirmation as c','c.invoice','=','a.invoice')
      ->where(function($q){ $q->whereNull('c.id')->orWhere('c.confirmation','yes'); })
      ->whereYear('a.tgl_adopt',$tahun)
      ->selectRaw('SUM(a.price) AS total, COUNT(*) AS pohon')->first();
    $pohon=DB::table('data_pohon')
      ->selectRaw("SUM(adopted='available') AS tersedia, SUM(adopted='adopted') AS teradopsi, COUNT(*) AS total")
      ->first();
    return response()->json([
      'value'=>'200',
      'total_dana'=>(int)$total,
      'tahun'=>$tahun,
      'dana_tahun_ini'=>(int)($tahunIni->total ?? 0),
      'pohon_tahun_ini'=>(int)($tahunIni->pohon ?? 0),
      'pohon'=>[
        'tersedia'=>(int)($pohon->tersedia ?? 0),
        'teradopsi'=>(int)($pohon->teradopsi ?? 0),
        'total'=>(int)($pohon->total ?? 0),
      ],
    ]);
  }

  public function integrasiUser(Request $request){
    if ($e=$this->integrasiAuth($request,'user')) return $e;
    [$hal,$per,$offset]=$this->halaman($request);
    $total=DB::table('member')->count();
    $rows=DB::table('member')
      ->orderByDesc('id')->skip($offset)->take($per)
      ->get(['id','name','emaile','hp','admin','aktif','mitra_id','confirmed','created_at']);
    return response()->json(['value'=>'200','page'=>$hal,'per_page'=>$per,'total'=>$total,'data'=>$rows]);
  }

  // ===== Desain sertifikat & kirim email oleh mitra =====
  private function mitraIdDariMember($idmember){
    $m=Member::find((int)$idmember);
    return $m && $m->mitra_id ? (int)$m->mitra_id : 0;
  }

  private function designSertifikatMitra($mitraId){
    return DB::table('mitra_sertifikat_designs')->where('mitra_id',$mitraId)->first();
  }

  // Batas email sertifikat per mitra per hari. Default diatur admin di
  // tabel pengaturan_aplikasi (kunci mitra_email_harian); tiap mitra bisa
  // punya batas khusus di mitra_sertifikat_designs.batas_email_harian.
  private function batasEmailMitraDefault(){
    $v=DB::table('pengaturan_aplikasi')->where('kunci','mitra_email_harian')->value('nilai');
    return ($v!==null && (int)$v>0) ? (int)$v : 20;
  }

  private function emailMitraHariIni(){
    return DB::table('audit_logs')
      ->where('endpoint','mitra/sertifikat/kirim')
      ->where('created_at','>=',date('Y-m-d').' 00:00:00');
  }

  private function kuotaEmailMitra($mitraId){
    $d=$this->designSertifikatMitra($mitraId);
    $default=$this->batasEmailMitraDefault();
    $khusus=($d && $d->batas_email_harian!==null) ? (int)$d->batas_email_harian : null;
    $batas=$khusus!==null ? $khusus : $default;
    $terpakai=$this->emailMitraHariIni()->where('mitra_id',$mitraId)->count();
    return ['batas'=>$batas,'khusus'=>$khusus,'default'=>$default,'terpakai'=>$terpakai,'sisa'=>max(0,$batas-$terpakai)];
  }

  public function mitrasertifikatkuota(Request $request){
    $mitraId=$this->mitraIdDariMember($request->input('idmember',0));
    if (!$mitraId) return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'],403);
    return response()->json(['value'=>'200','data'=>$this->kuotaEmailMitra($mitraId)]);
  }

  public function adminMitraSertifikatBatas(Request $request){
    if (!$this->adminKeyValid($request)) return response()->json(['value'=>'403','pesan'=>'Forbidden'],403);
    $iduser=(int)$request->input('iduser',0) ?: null;
    if ($request->has('batas_default')) {
      $n=filter_var($request->input('batas_default'),FILTER_VALIDATE_INT);
      if ($n===false || $n<1 || $n>1000) return response()->json(['value'=>'400','pesan'=>'Batas default harus 1–1000 email per hari'],400);
      DB::table('pengaturan_aplikasi')->updateOrInsert(
        ['kunci'=>'mitra_email_harian'],
        ['nilai'=>(string)$n,'updated_by'=>$iduser,'updated_at'=>now()]
      );
      return response()->json(['value'=>'200','pesan'=>'Batas default diperbarui menjadi '.$n.' email per hari']);
    }
    $id=(int)$request->input('id',0);
    if (!$id) return response()->json(['value'=>'400','pesan'=>'Parameter tidak valid'],400);
    $mentah=trim((string)$request->input('batas',''));
    $batas=null;
    if ($mentah!=='') {
      $batas=filter_var($mentah,FILTER_VALIDATE_INT);
      if ($batas===false || $batas<0 || $batas>1000) return response()->json(['value'=>'400','pesan'=>'Batas khusus harus 0–1000 email per hari'],400);
    }
    $ubah=DB::table('mitra_sertifikat_designs')->where('id',$id)->update(['batas_email_harian'=>$batas,'updated_at'=>now()]);
    if (!$ubah && !DB::table('mitra_sertifikat_designs')->where('id',$id)->exists()) {
      return response()->json(['value'=>'404','pesan'=>'Data mitra tidak ditemukan'],404);
    }
    return response()->json(['value'=>'200','pesan'=>$batas===null ? 'Batas mitra kembali mengikuti default' : 'Batas mitra diperbarui menjadi '.$batas.' email per hari']);
  }

  public function mitrasertifikatdesignget(Request $request){
    $mitraId=(int)$request->input('mitra_id',0);
    if (!$mitraId) $mitraId=$this->mitraIdDariMember($request->input('idmember',0));
    if (!$mitraId) return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
    $d=$this->designSertifikatMitra($mitraId);
    if (!$d) return response()->json(['value'=>'200','data'=>null]);
    return response()->json(['value'=>'200','data'=>[
      'id'=>$d->id,
      'mitra_id'=>$d->mitra_id,
      'logo_url'=>$d->logo_file ? url('assets/'.$d->logo_file) : null,
      'latar_url'=>!empty($d->latar_file) ? url('assets/'.$d->latar_file) : null,
      'logo_x'=>$d->logo_x!==null ? (float)$d->logo_x : null,
      'logo_y'=>$d->logo_y!==null ? (float)$d->logo_y : null,
      'logo_w'=>$d->logo_w!==null ? (float)$d->logo_w : null,
      'nama_organisasi'=>$d->nama_organisasi,
      'ucapan'=>$d->ucapan,
      'status'=>$d->status,
      'approved_at'=>$d->approved_at,
    ]]);
  }

  public function mitrasertifikatdesignsimpan(Request $request){
    $mitraId=$this->mitraIdDariMember($request->input('idmember',0));
    if (!$mitraId) return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
    $nama=trim((string)$request->input('nama_organisasi',''));
    $ucapan=trim((string)$request->input('ucapan',''));
    if ($nama==='') return response()->json(['value'=>'400','pesan'=>'Nama organisasi wajib diisi'], 400);
    if (mb_strlen($ucapan)>200) return response()->json(['value'=>'400','pesan'=>'Ucapan maksimal 200 karakter'], 400);
    $file=$request->file('logo');
    $logo=null;
    if ($file) {
      if (!$file->isValid()) return response()->json(['value'=>'400','pesan'=>'File logo tidak valid'], 400);
      $ext=strtolower($file->getClientOriginalExtension());
      if (!in_array($ext,['png','webp','jpg','jpeg'])) {
        return response()->json(['value'=>'400','pesan'=>'Logo harus PNG/JPG/WebP'], 400);
      }
      if ($file->getSize()>2*1024*1024) {
        return response()->json(['value'=>'400','pesan'=>'Ukuran logo maksimal 2MB'], 400);
      }
      $logo='mitralogo_'.$mitraId.'_'.time().'_'.substr(md5(uniqid('',true)),0,6).'.'.$ext;
      $dest=base_path('public/assets');
      if (!file_exists($dest)) mkdir($dest,0775,true);
      $file->move($dest,$logo);
    }
    // Latar sertifikat khusus mitra (opsional): landscape rasio ±A4
    // (828:585.6 ≈ 1,414), lebar minimal 1200 px, maks 3 MB.
    $latar=null;
    $fileLatar=$request->file('latar');
    if ($fileLatar) {
      if (!$fileLatar->isValid()) return response()->json(['value'=>'400','pesan'=>'File latar sertifikat tidak valid'], 400);
      $extL=strtolower($fileLatar->getClientOriginalExtension());
      if (!in_array($extL,['png','webp','jpg','jpeg'])) {
        return response()->json(['value'=>'400','pesan'=>'Latar sertifikat harus PNG/JPG/WebP'], 400);
      }
      if ($fileLatar->getSize()>3*1024*1024) {
        return response()->json(['value'=>'400','pesan'=>'Ukuran latar sertifikat maksimal 3MB'], 400);
      }
      $dim=@getimagesize($fileLatar->getRealPath());
      if (!$dim || $dim[0]<1200) {
        return response()->json(['value'=>'400','pesan'=>'Latar sertifikat minimal lebar 1200 px'], 400);
      }
      $rasio=$dim[0]/max(1,$dim[1]);
      if ($rasio<1.34 || $rasio>1.49) {
        return response()->json(['value'=>'400','pesan'=>'Latar sertifikat harus landscape dengan rasio A4 (mis. 3508×2480 atau 1754×1240 px)'], 400);
      }
      $latar='mitralatar_'.$mitraId.'_'.time().'_'.substr(md5(uniqid('',true)),0,6).'.'.$extL;
      $destL=base_path('public/assets');
      if (!file_exists($destL)) mkdir($destL,0775,true);
      $fileLatar->move($destL,$latar);
    }
    // Posisi & lebar logo dalam persen lembar sertifikat (kiri-atas logo).
    // Kosong = posisi bawaan (pojok kiri atas).
    $logoX=null; $logoY=null; $logoW=null;
    if ($request->filled('logo_x') && $request->filled('logo_y') && $request->filled('logo_w')) {
      $logoW=max(4.0,min(40.0,(float)$request->input('logo_w')));
      $logoX=max(0.0,min(100.0-$logoW,(float)$request->input('logo_x')));
      $logoY=max(0.0,min(95.0,(float)$request->input('logo_y')));
      $logoX=round($logoX,2); $logoY=round($logoY,2); $logoW=round($logoW,2);
    }
    $lama=$this->designSertifikatMitra($mitraId);
    if ($lama && $lama->logo_file && !$logo && !$request->boolean('hapus_logo')) $logo=$lama->logo_file;
    if ($lama && !empty($lama->latar_file) && !$latar && !$request->boolean('hapus_latar')) $latar=$lama->latar_file;
    DB::table('mitra_sertifikat_designs')->updateOrInsert(
      ['mitra_id'=>$mitraId],
      [
        'logo_file'=>$logo,
        'latar_file'=>$latar,
        'logo_x'=>$logoX,
        'logo_y'=>$logoY,
        'logo_w'=>$logoW,
        'nama_organisasi'=>$nama,
        'ucapan'=>$ucapan,
        'status'=>'pending',
        'approved_by'=>null,
        'approved_at'=>null,
        'updated_at'=>now(),
        'created_at'=>$lama ? $lama->created_at : now(),
      ]
    );
    return response()->json(['value'=>'200','pesan'=>'Desain tersimpan, menunggu persetujuan admin.']);
  }

  public function adminMitraSertifikatList(Request $request){
    if (!$this->adminKeyValid($request)) return response()->json(['value'=>'403','pesan'=>'Forbidden'],403);
    $rows=DB::table('mitra_sertifikat_designs as d')
      ->leftJoin('mitra as m','m.id','=','d.mitra_id')
      ->orderByDesc('d.id')
      ->get([
        'd.id','d.mitra_id','d.logo_file','d.latar_file','d.logo_x','d.logo_y','d.logo_w','d.nama_organisasi','d.ucapan','d.status',
        'd.approved_at','d.created_at','m.nama as nama_mitra','d.batas_email_harian'
      ]);
    $terpakai=$this->emailMitraHariIni()->whereNotNull('mitra_id')
      ->groupBy('mitra_id')->pluck(DB::raw('COUNT(*)'),'mitra_id');
    $default=$this->batasEmailMitraDefault();
    $rows=$rows->map(function($r) use ($terpakai){
        $r->logo_url=$r->logo_file ? url('assets/'.$r->logo_file) : null;
        $r->latar_url=$r->latar_file ? url('assets/'.$r->latar_file) : null;
        $r->batas_email_harian=$r->batas_email_harian!==null ? (int)$r->batas_email_harian : null;
        $r->email_hari_ini=(int)($terpakai[$r->mitra_id] ?? 0);
        return $r;
      });
    return response()->json(['value'=>'200','data'=>$rows,'batas_default'=>$default]);
  }

  public function adminMitraSertifikatStatus(Request $request){
    if (!$this->adminKeyValid($request)) return response()->json(['value'=>'403','pesan'=>'Forbidden'],403);
    $id=(int)$request->input('id');
    $status=(string)$request->input('status');
    if (!$id || !in_array($status,['approved','rejected'],true)) {
      return response()->json(['value'=>'400','pesan'=>'Parameter tidak valid'],400);
    }
    DB::table('mitra_sertifikat_designs')->where('id',$id)->update([
      'status'=>$status,
      'approved_by'=>(int)$request->input('iduser',0) ?: null,
      'approved_at'=>$status==='approved' ? now() : null,
      'updated_at'=>now(),
    ]);
    return response()->json(['value'=>'200','pesan'=>'Status diperbarui']);
  }

  public function mitrasertifikatkirim(Request $request){
    $mitraId=$this->mitraIdDariMember($request->input('idmember',0));
    if (!$mitraId) return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'],403);
    $certnum=trim((string)$request->input('certnum'));
    $to=trim((string)$request->input('to_email'));
    $toName=trim((string)$request->input('to_name'));
    $pesan=trim((string)$request->input('pesan'));
    if ($certnum==='') return response()->json(['value'=>'400','pesan'=>'Pilih sertifikat'],400);
    if (!filter_var($to,FILTER_VALIDATE_EMAIL)) return response()->json(['value'=>'400','pesan'=>'Email tujuan tidak valid'],400);
    if ($pesan==='' || mb_strlen($pesan)>300) return response()->json(['value'=>'400','pesan'=>'Pesan wajib diisi, maksimal 300 karakter'],400);

    // CC (opsional): maks 3 alamat, dipisah koma/titik koma/spasi.
    $cc=[];
    foreach (preg_split('/[\s,;]+/',trim((string)$request->input('cc')),-1,PREG_SPLIT_NO_EMPTY) as $alamat) {
      if (!filter_var($alamat,FILTER_VALIDATE_EMAIL)) return response()->json(['value'=>'400','pesan'=>'Email CC tidak valid: '.$alamat],400);
      $kecil=mb_strtolower($alamat);
      if ($kecil===mb_strtolower($to) || isset($cc[$kecil])) continue;
      $cc[$kecil]=$alamat;
    }
    if (count($cc)>3) return response()->json(['value'=>'400','pesan'=>'CC maksimal 3 alamat email'],400);
    $cc=array_values($cc);

    // Lampiran kartu ucapan versi mitra (opsional): JPG/PNG/PDF maks 5 MB.
    // Tidak disimpan di server — hanya diteruskan sebagai lampiran email.
    $lampiran=[];
    $namaKartu=null;
    if ($request->hasFile('kartu')) {
      $f=$request->file('kartu');
      if (!$f->isValid()) return response()->json(['value'=>'400','pesan'=>'File kartu ucapan gagal diunggah'],400);
      if ($f->getSize()>5*1024*1024) return response()->json(['value'=>'400','pesan'=>'Kartu ucapan maksimal 5 MB'],400);
      $ekstensi=['image/jpeg'=>'jpg','image/png'=>'png','application/pdf'=>'pdf'];
      $mime=(string)$f->getMimeType();
      if (!isset($ekstensi[$mime])) return response()->json(['value'=>'400','pesan'=>'Kartu ucapan harus berupa JPG, PNG, atau PDF'],400);
      $dasar=pathinfo((string)$f->getClientOriginalName(),PATHINFO_FILENAME);
      $dasar=trim(preg_replace('/[^A-Za-z0-9 ._-]+/','',$dasar));
      $namaKartu=mb_substr($dasar!=='' ? $dasar : 'Kartu-Ucapan',0,80).'.'.$ekstensi[$mime];
      $lampiran[]=['filename'=>$namaKartu,'content'=>base64_encode(file_get_contents($f->getRealPath()))];
    }

    $adopsi=Dataadopsi::where('certnum',$certnum)->first();
    if (!$adopsi) return response()->json(['value'=>'404','pesan'=>'Sertifikat tidak ditemukan'],404);
    $programMitra=$adopsi->program_id ? ProgramMitra::where('id',$adopsi->program_id)->value('mitra_id') : null;
    $pemilik=(int)($adopsi->mitra_id ?: $programMitra);
    if ($pemilik!==$mitraId) return response()->json(['value'=>'403','pesan'=>'Sertifikat bukan milik mitra Anda'],403);

    $design=$this->designSertifikatMitra($mitraId);
    if (!$design || $design->status!=='approved') {
      return response()->json(['value'=>'403','pesan'=>'Desain sertifikat belum disetujui admin'],403);
    }

    $kuota=$this->kuotaEmailMitra($mitraId);
    if ($kuota['sisa']<=0) {
      return response()->json(['value'=>'429','pesan'=>'Batas '.$kuota['batas'].' email per hari tercapai','kuota'=>$kuota],429);
    }

    $member=Member::find((int)$request->input('idmember',0));
    $organisasi=$design->nama_organisasi ?: ($member ? $member->name : 'Mitra');
    $link=rtrim((string)env('WEB_URL','https://pohonasuh.io'),'/').'/sertifikat/'.str_replace('%2F','/',rawurlencode($certnum));
    $isi='Halo '.e($toName ?: 'Bapak/Ibu').',<br><br>'
      .'Bersama ini kami sampaikan sertifikat adopsi pohon dari '.e($organisasi).'.<br><br>'
      .(trim((string)$design->ucapan)!=='' ? '<em>'.nl2br(e($design->ucapan)).'</em><br><br>' : '')
      .'<strong>Pesan kami:</strong><br>'.nl2br(e($pesan))
      .($namaKartu ? '<br><br>📎 Kartu ucapan dari '.e($organisasi).' kami lampirkan pada email ini.' : '');
    $html=$this->templateEmail(
      'Sertifikat Adopsi dari '.$organisasi,
      $isi,
      'Lihat Sertifikat',
      $link,
      'Email ini dikirim oleh '.$organisasi.' melalui Pohon Asuh. Balas email ini untuk menghubungi mereka.'
    );
    $terkirim=$this->kirimEmailResend($to,'Sertifikat Adopsi dari '.$organisasi.' — Pohon Asuh',$html,$member ? $member->emaile : null,$lampiran,$cc);
    if (!$terkirim) return response()->json(['value'=>'500','pesan'=>'Email gagal dikirim'],500);

    // Email sudah terkirim — kegagalan mencatat log tidak boleh membuat
    // pengiriman dilaporkan gagal ke mitra.
    try {
      DB::table('audit_logs')->insert([
        'user_id'=>(int)$request->input('idmember',0),
        'user_name'=>$member ? $member->name : 'mitra',
        'role'=>'mitra',
        'method'=>'POST',
        'endpoint'=>'mitra/sertifikat/kirim',
        'ip'=>$request->ip(),
        'status'=>200,
        'mitra_id'=>$mitraId,
        'created_at'=>now(),
        'updated_at'=>now(),
        'keterangan'=>'Kirim sertifikat '.$certnum.' ke '.$to.(!empty($cc) ? ' (CC: '.implode(', ',$cc).')' : '').($namaKartu ? ' (lampiran kartu ucapan: '.$namaKartu.')' : ''),
      ]);
    } catch (\Throwable $e) {
      Log::error('Audit kirim sertifikat gagal: '.$e->getMessage());
    }
    return response()->json(['value'=>'200','pesan'=>'Sertifikat terkirim ke '.$to.(!empty($cc) ? ' (CC '.implode(', ',$cc).')' : '').($namaKartu ? ' beserta kartu ucapan' : ''),'sisa'=>max(0,$kuota['sisa']-1)]);
  }

  public function sertifikatfileget(Request $request){
    $certnum=trim((string)$request->input('certnum'));
    if ($certnum==='') return response()->json(['value'=>'400','pesan'=>'certnum wajib'],400);
    $row=DB::table('sertifikat_files')->where('certnum',$certnum)->first();
    if (!$row) return response()->json(['value'=>'200','data'=>null]);
    return response()->json(['value'=>'200','data'=>[
      'certnum'=>$row->certnum,
      'desa'=>$row->desa,
      'tahun'=>$row->tahun,
      'jpg'=>$row->file_jpg,
      'pdf'=>$row->file_pdf,
    ]]);
  }

  public function tambahblog(Request $request){
    $name = trim((string)$request->input('name'));
    $deskripsi = trim((string)$request->input('deskripsi'));
    $kategori = trim((string)$request->input('kategori'));
    $idmember = (int)$request->input('idmember');
    $cover = trim((string)$request->input('cover'));
    if ($name === '' || $deskripsi === '' || $kategori === '') {
      return response()->json(['value' => '400', 'pesan' => 'Judul, deskripsi, dan kategori wajib diisi'], 400);
    }
    if (!in_array($kategori, ['artikel', 'berita'])) {
      return response()->json(['value' => '400', 'pesan' => 'Kategori harus artikel atau berita'], 400);
    }
    if (!Member::where('id', $idmember)->exists()) {
      return response()->json(['value' => '404', 'pesan' => 'Penulis tidak ditemukan'], 404);
    }
    $b = new Blog();
    $b->name = $name;
    $b->deskripsi = $deskripsi;
    $b->kategori = $kategori;
    $b->idmember = $idmember;
    $b->viewer = 0;
    $b->cover = $cover !== '' ? $cover : null;
    $b->save();
    return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $b->id]);
  }

  public function editblog(Request $request){
    $b = Blog::find($request->id);
    if (!$b) {
      return response()->json(['value' => '404', 'pesan' => 'Artikel tidak ditemukan'], 404);
    }
    if ($request->filled('name')) $b->name = trim((string)$request->input('name'));
    if ($request->filled('deskripsi')) $b->deskripsi = trim((string)$request->input('deskripsi'));
    if ($request->filled('kategori')) {
      $kategori = trim((string)$request->input('kategori'));
      if (!in_array($kategori, ['artikel', 'berita'])) {
        return response()->json(['value' => '400', 'pesan' => 'Kategori harus artikel atau berita'], 400);
      }
      $b->kategori = $kategori;
    }
    if ($request->filled('cover')) $b->cover = trim((string)$request->input('cover'));
    $b->save();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  public function hapusblog(Request $request){
    $b = Blog::find($request->id);
    if (!$b) {
      return response()->json(['value' => '404', 'pesan' => 'Artikel tidak ditemukan'], 404);
    }
    $b->delete();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  // ===== CRUD slider untuk admin web (satu slider untuk web & mobile) =====

  public function tambahslider(Request $request){
    $judul = trim((string)$request->input('judul'));
    $deskripsi = trim((string)$request->input('deskripsi'));
    $gambar = trim((string)$request->input('gambar'));
    if ($judul === '' || $deskripsi === '' || $gambar === '') {
      return response()->json(['value' => '400', 'pesan' => 'Judul, deskripsi, dan gambar wajib diisi'], 400);
    }
    $s = new Slider();
    $s->judul = $judul;
    $s->deskripsi = $deskripsi;
    $s->gambar = $gambar; // filename polos di public/assets (pola sama dgn blog)
    $s->button_label = trim((string)$request->input('button_label', '')) ?: null;
    $s->button_url = trim((string)$request->input('button_url', '')) ?: null;
    $s->button_aktif = (int)$request->input('button_aktif', 0) === 1 ? 1 : 0;
    $s->save();
    return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $s->id]);
  }

  public function editslider(Request $request){
    $s = Slider::find($request->id);
    if (!$s) {
      return response()->json(['value' => '404', 'pesan' => 'Slider tidak ditemukan'], 404);
    }
    if ($request->filled('judul')) $s->judul = trim((string)$request->input('judul'));
    if ($request->filled('deskripsi')) $s->deskripsi = trim((string)$request->input('deskripsi'));
    if ($request->filled('gambar')) $s->gambar = trim((string)$request->input('gambar'));
    if ($request->has('button_label')) $s->button_label = trim((string)$request->input('button_label')) ?: null;
    if ($request->has('button_url')) $s->button_url = trim((string)$request->input('button_url')) ?: null;
    if ($request->has('button_aktif')) $s->button_aktif = (int)$request->input('button_aktif') === 1 ? 1 : 0;
    $s->save();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  public function hapusslider(Request $request){
    $s = Slider::find($request->id);
    if (!$s) {
      return response()->json(['value' => '404', 'pesan' => 'Slider tidak ditemukan'], 404);
    }
    $s->delete();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  // ===== CRUD template sertifikat untuk admin web =====
  // Pilihan template hanya di link share (?tpl=) — tidak persist ke
  // data_adopsi; file fisik TIDAK dihapus saat row dihapus (pola slider),
  // link lama otomatis fallback ke template utama/bg bawaan.

  public function tambahtemplate(Request $request){
    $nama = trim((string)$request->input('nama'));
    $file = trim((string)$request->input('file'));
    if ($nama === '' || $file === '') {
      return response()->json(['value' => '400', 'pesan' => 'Nama dan file gambar wajib diisi'], 400);
    }
    $t = new TemplateSertifikat();
    $t->nama = $nama;
    $t->file = $file; // filename polos hasil uploadcover di public/assets
    $t->aktif = 1;
    $t->utama = $request->input('utama') == 1 ? 1 : 0;
    $t->save();
    if ($t->utama) {
      DB::table('template_sertifikat')->where('id', '!=', $t->id)->update(['utama' => 0]);
    }
    return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $t->id]);
  }

  public function edittemplate(Request $request){
    $t = TemplateSertifikat::find($request->id);
    if (!$t) {
      return response()->json(['value' => '404', 'pesan' => 'Template tidak ditemukan'], 404);
    }
    $utamaLama = (int)$t->utama;
    if ($request->filled('nama')) $t->nama = trim((string)$request->input('nama'));
    if ($request->filled('file')) $t->file = trim((string)$request->input('file'));
    if ($request->filled('utama')) {
      if ((int)$request->input('utama') === 1) {
        // template utama wajib aktif — default sertifikat tak boleh mati
        $t->utama = 1;
        $t->aktif = 1;
        DB::table('template_sertifikat')->where('id', '!=', $t->id)->update(['utama' => 0]);
      } else {
        $t->utama = 0;
      }
    }
    if ($request->filled('aktif')) {
      $t->aktif = (int)$request->input('aktif') === 1 ? 1 : 0;
    }
    // Default tak boleh mati: utama=1 pasti aktif, dan template yang SAAT
    // INI utama tidak boleh dilepas + dinonaktifkan sekaligus (silently
    // mengubah default semua sertifikat). Template biasa bebas dinonaktifkan.
    if ((int)$t->utama === 1 && (int)$t->aktif === 0) {
      return response()->json(['value' => '400', 'pesan' => 'Template utama tidak bisa dinonaktifkan — jadikan template lain sebagai utama terlebih dahulu'], 400);
    }
    if ($utamaLama === 1 && (int)$t->utama === 0 && (int)$t->aktif === 0) {
      return response()->json(['value' => '400', 'pesan' => 'Template utama tidak bisa dinonaktifkan — jadikan template lain sebagai utama terlebih dahulu'], 400);
    }
    $t->save();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  public function hapustemplate(Request $request){
    $t = TemplateSertifikat::find($request->id);
    if (!$t) {
      return response()->json(['value' => '404', 'pesan' => 'Template tidak ditemukan'], 404);
    }
    $t->delete();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  // ===== CRUD template share "Bagikan Aksi Saya" (per desa, story
  // 1080x1920). utama unik PER DESA; scoping petugas via pivot
  // desa_petugas (pola laporanlist) — kolom desa menyimpan desa.nama.
  // File fisik TIDAK dihapus saat row dihapus (pola slider/template).

  // Nama desa yang boleh dikelola petugas tsb (kosong = tanpa batas).
  private function desaPetugas($idpetugas){
    if (!$idpetugas) return null;
    $iddesa = DesaPetugas::where('idpetugas', $idpetugas)->pluck('iddesa');
    return Desa::whereIn('id', $iddesa)->pluck('nama')->all();
  }

  public function templatesharelist(Request $request){
    $q = TemplateShare::query();
    $petugas = $this->desaPetugas($request->input('idpetugas'));
    if ($petugas !== null) {
      $q->whereIn('desa', $petugas);
    }
    if ($request->filled('desa')) {
      $q->where('desa', trim((string)$request->input('desa')));
    }
    $items = [];
    foreach ($q->orderBy('desa')->orderBy('id')->get() as $t) {
      $items[] = [
        'id' => $t->id,
        'desa' => $t->desa,
        'nama' => $t->nama,
        'subtext' => (string)($t->subtext ?? ''),
        'file' => $t->file,
        'aktif' => (int)$t->aktif,
        'utama' => (int)$t->utama,
      ];
    }
    return response()->json($items);
  }

  public function tambahtemplateshare(Request $request){
    $desa = strtolower(trim((string)$request->input('desa')));
    $nama = trim((string)$request->input('nama'));
    $file = trim((string)$request->input('file'));
    if ($desa === '' || $nama === '' || $file === '') {
      return response()->json(['value' => '400', 'pesan' => 'Desa, nama, dan file gambar wajib diisi'], 400);
    }
    if (!Desa::where('nama', $desa)->exists()) {
      return response()->json(['value' => '400', 'pesan' => 'Desa tidak ditemukan'], 400);
    }
    $petugas = $this->desaPetugas($request->input('idpetugas'));
    if ($petugas !== null && !in_array($desa, $petugas, true)) {
      return response()->json(['value' => '403', 'pesan' => 'Anda hanya boleh mengelola template desa Anda'], 403);
    }
    $t = new TemplateShare();
    $t->desa = $desa;
    $t->nama = $nama;
    $t->subtext = trim((string)$request->input('subtext'));
    $t->file = $file;
    $t->aktif = 1;
    $t->utama = $request->input('utama') == 1 ? 1 : 0;
    $t->save();
    if ($t->utama) {
      DB::table('template_share')->where('desa', $t->desa)->where('id', '!=', $t->id)->update(['utama' => 0]);
    }
    return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $t->id]);
  }

  public function edittemplateshare(Request $request){
    $t = TemplateShare::find($request->id);
    if (!$t) {
      return response()->json(['value' => '404', 'pesan' => 'Template tidak ditemukan'], 404);
    }
    $petugas = $this->desaPetugas($request->input('idpetugas'));
    if ($petugas !== null && !in_array($t->desa, $petugas, true)) {
      return response()->json(['value' => '403', 'pesan' => 'Anda hanya boleh mengelola template desa Anda'], 403);
    }
    if ($request->filled('nama')) $t->nama = trim((string)$request->input('nama'));
    if ($request->exists('subtext')) $t->subtext = trim((string)$request->input('subtext'));
    if ($request->filled('file')) $t->file = trim((string)$request->input('file'));
    if ($request->filled('utama')) {
      if ((int)$request->input('utama') === 1) {
        $t->utama = 1;
        $t->aktif = 1;
        DB::table('template_share')->where('desa', $t->desa)->where('id', '!=', $t->id)->update(['utama' => 0]);
      } else {
        $t->utama = 0;
      }
    }
    if ($request->filled('aktif')) {
      $t->aktif = (int)$request->input('aktif') === 1 ? 1 : 0;
    }
    // utama per desa wajib aktif — default desa tak boleh mati
    if ((int)$t->utama === 1 && (int)$t->aktif === 0) {
      return response()->json(['value' => '400', 'pesan' => 'Template utama tidak bisa dinonaktifkan — jadikan template lain sebagai utama terlebih dahulu'], 400);
    }
    $t->save();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  public function hapustemplateshare(Request $request){
    $t = TemplateShare::find($request->id);
    if (!$t) {
      return response()->json(['value' => '404', 'pesan' => 'Template tidak ditemukan'], 404);
    }
    $petugas = $this->desaPetugas($request->input('idpetugas'));
    if ($petugas !== null && !in_array($t->desa, $petugas, true)) {
      return response()->json(['value' => '403', 'pesan' => 'Anda hanya boleh mengelola template desa Anda'], 403);
    }
    $t->delete();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  // ===== Konten halaman "Tentang Pohon Asuh" (edit via admin web) =====

  private function bentukTentang($semuaLangkah){
    $t = Tentang::find(1);
    $langkah = [];
    $q = TentangLangkah::orderBy('urutan')->orderBy('id');
    foreach (($semuaLangkah ? $q : $q->where('aktif', 1))->get() as $l) {
      $item = [
        'id' => $l->id,
        'judul' => $l->judul,
        'isi' => $l->isi,
      ];
      if ($semuaLangkah) $item['aktif'] = (int)$l->aktif;
      $langkah[] = $item;
    }
    return [
      'judul' => $t ? $t->judul : null,
      'deskripsi' => $t ? $t->deskripsi : null,
      'mekanisme' => $t ? $t->mekanisme : null,
      'langkah' => $langkah,
    ];
  }

  public function tentangpublik(){
    return response()->json($this->bentukTentang(false));
  }

  // Versi admin: sertakan langkah nonaktif + flag aktif (muat form edit).
  public function tentangkonten(){
    return response()->json($this->bentukTentang(true));
  }

  // Simpan seluruh konten: row tunggal tentang (id=1) + sync langkah.
  // langkah = string JSON [{id?, judul, isi, aktif}] — urutan array = urutan.
  public function simpantentang(Request $request){
    $judul = trim((string)$request->input('judul'));
    $deskripsi = trim((string)$request->input('deskripsi'));
    $mekanisme = trim((string)$request->input('mekanisme'));
    $langkah = json_decode((string)$request->input('langkah'), true);
    if (!is_array($langkah)) {
      $langkah = [];
    }
    foreach ($langkah as $l) {
      if (trim((string)($l['judul'] ?? '')) === '' || trim((string)($l['isi'] ?? '')) === '') {
        return response()->json(['value' => '400', 'pesan' => 'Setiap langkah wajib punya judul dan isi'], 400);
      }
    }
    Tentang::updateOrCreate(['id' => 1], [
      'judul' => $judul !== '' ? $judul : null,
      'deskripsi' => $deskripsi !== '' ? $deskripsi : null,
      'mekanisme' => $mekanisme !== '' ? $mekanisme : null,
    ]);
    $idAda = [];
    foreach (array_values($langkah) as $i => $l) {
      $data = [
        'judul' => trim((string)$l['judul']),
        'isi' => trim((string)$l['isi']),
        'urutan' => $i,
        'aktif' => (int)($l['aktif'] ?? 1) === 0 ? 0 : 1,
      ];
      if (!empty($l['id'])) {
        $row = TentangLangkah::find((int)$l['id']);
        if ($row) {
          $row->update($data);
          $idAda[] = $row->id;
        }
      }
      if (empty($l['id']) || !in_array((int)$l['id'], $idAda)) {
        $idAda[] = TentangLangkah::create($data)->id;
      }
    }
    TentangLangkah::whereNotIn('id', $idAda)->delete();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  // ===== Edit/hapus pohon untuk admin web =====

  // Upload foto (param file "foto"): simpan ke public/upload/<folder>,
  // balas [url|null, errorResponse|null]. URL dibangun dari origin request
  // sehingga selalu menunjuk server API. Dipakai bersama pohon & lokasi.
  private function prosesUploadFoto(Request $request, $folder, $paramKey){
    if (!$request->hasFile('foto')) return [null, null];
    $file = $request->file('foto');
    $ext = strtolower($file->getClientOriginalExtension());
    if (!in_array($ext, ['jpg','jpeg','png','webp'])) {
      return [null, response()->json(['value' => '400', 'pesan' => 'Ekstensi foto harus jpg/jpeg/png/webp'], 400)];
    }
    if ($file->getSize() > 2 * 1024 * 1024) {
      return [null, response()->json(['value' => '400', 'pesan' => 'Ukuran foto maksimal 2MB'], 400)];
    }
    $kode = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$request->input($paramKey));
    $name_file = $folder.'_'.$kode.'_'.time().'_'.strtoupper(substr(md5(uniqid(rand(), true)), 0, 4)).'.'.$ext;
    $destinationPath = base_path('public/upload/'.$folder);
    if (!file_exists($destinationPath)) {
      mkdir($destinationPath, 0775, true);
    }
    $file->move($destinationPath, $name_file);
    $url = $request->getSchemeAndHttpHost().str_replace('/index.php', '', $request->getBaseUrl()).'/upload/'.$folder.'/'.$name_file;
    return [$url, null];
  }

  private function prosesFotoPohon(Request $request){
    return $this->prosesUploadFoto($request, 'pohon', 'idpohon');
  }

  private function prosesFotoLokasi(Request $request){
    return $this->prosesUploadFoto($request, 'lokasi', 'nama');
  }

  public function editpohon(Request $request){
    $idpohon = trim((string)$request->input('idpohon'));
    $p = Pohon::where('idpohon', $idpohon)->first();
    if (!$p) {
      return response()->json(['value' => '404', 'pesan' => 'Pohon tidak ditemukan'], 404);
    }
    if ($request->filled('localname')) $p->localname = trim((string)$request->input('localname'));
    if ($request->filled('species')) $p->species = trim((string)$request->input('species'));
    if ($request->filled('family')) $p->family = trim((string)$request->input('family'));
    if ($request->filled('desa')) {
      $desaNama = trim((string)$request->input('desa'));
      if (!Desa::where('nama', $desaNama)->exists()) {
        return response()->json(['value' => '404', 'pesan' => 'Desa tidak ditemukan'], 404);
      }
      $p->desa = $desaNama;
    }
    if ($request->filled('diameter')) $p->diameter = (int)$request->input('diameter');
    if ($request->filled('tinggi')) $p->tinggi = (int)$request->input('tinggi');
    if ($request->filled('harga')) {
      $harga = (int)$request->input('harga');
      if ($harga <= 0) {
        return response()->json(['value' => '400', 'pesan' => 'Harga harus lebih dari 0'], 400);
      }
      $p->harga = $harga;
      $p->price = $harga;
    }
    [$fotoUrl, $fotoErr] = $this->prosesFotoPohon($request);
    if ($fotoErr) return $fotoErr;
    if ($fotoUrl !== null) $p->foto_pohon = $fotoUrl;
    elseif ($request->filled('foto_pohon')) $p->foto_pohon = trim((string)$request->input('foto_pohon'));
    $p->save();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  public function hapuspohon(Request $request){
    $idpohon = trim((string)$request->input('idpohon'));
    $p = Pohon::where('idpohon', $idpohon)->first();
    if (!$p) {
      return response()->json(['value' => '404', 'pesan' => 'Pohon tidak ditemukan'], 404);
    }
    if ($p->adopted !== 'available') {
      return response()->json(['value' => '409', 'pesan' => 'Pohon sudah diadopsi/dipesan, tidak bisa dihapus'], 409);
    }
    if (Dataadopsi::where('idpohon', $idpohon)->exists()) {
      return response()->json(['value' => '409', 'pesan' => 'Pohon punya riwayat order, tidak bisa dihapus'], 409);
    }
    $p->delete();
    return response()->json(['value' => '200', 'pesan' => 'Success']);
  }

  // ===== Pembekuan pohon & reservasi oleh admin =====

  // Pembekuan dianggap aktif bila beku='yes' dan batas waktunya belum lewat.
  // beku_sampai NULL = dibekukan sampai dibuka manual oleh admin.
  private function pohonBekuAktif($p){
    if (!$p) return false;
    if (strtolower(trim((string) $p->beku)) !== 'yes') return false;
    $sampai = $p->beku_sampai ?? null;
    if ($sampai) {
      $t = strtotime((string) $sampai);
      if ($t !== false && date('Y-m-d') > date('Y-m-d', $t)) return false;
    }
    return true;
  }

  // Buka otomatis pembekuan sementara yang sudah lewat (lazy, tanpa cron).
  // Dipanggil dari endpoint baca pohon agar badge & ketersediaan konsisten.
  private function bukaBekuKedaluwarsa(){
    Pohon::where('beku', 'yes')
      ->whereNotNull('beku_sampai')
      ->where('beku_sampai', '<', date('Y-m-d'))
      ->update(['beku' => 'no', 'beku_alasan' => null, 'beku_sampai' => null]);
  }

  // Pohon boleh diadopsi pengunjung bila: belum diadopsi/dipesan siapa pun,
  // tidak sedang dibekukan aktif, dan tidak sedang direservasi admin.
  private function pohonBisaDiadopsi($p){
    if (!$p) return false;
    return $p->adopted === 'available'
      && !$this->pohonBekuAktif($p)
      && (int) ($p->reserved_admin ?? 0) === 0;
  }

  // Validasi input pembekuan: alasan wajib, tanggal berakhir opsional
  // (format Y-m-d, tidak boleh di masa lalu).
  private function validasiBeku(Request $request){
    $alasan = mb_substr(trim((string) $request->input('alasan')), 0, 255);
    $sampai = trim((string) $request->input('sampai'));
    if ($alasan === '') {
      return [null, null, response()->json([
        'value' => '400',
        'pesan' => 'Alasan pembekuan wajib diisi',
      ], 400)];
    }
    if ($sampai !== '') {
      if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sampai)) {
        return [null, null, response()->json([
          'value' => '400',
          'pesan' => 'Tanggal berakhir tidak valid',
        ], 400)];
      }
      if ($sampai < date('Y-m-d')) {
        return [null, null, response()->json([
          'value' => '400',
          'pesan' => 'Tanggal berakhir tidak boleh di masa lalu',
        ], 400)];
      }
    }
    return [$alasan, $sampai !== '' ? $sampai : null, null];
  }

  private function ubahBekuPohon(Request $request){
    $idpohon = trim((string) $request->input('idpohon'));
    $beku = strtolower(trim((string) $request->input('beku', 'yes'))) === 'yes' ? 'yes' : 'no';
    $p = Pohon::where('idpohon', $idpohon)->first();
    if (!$p) {
      return response()->json(['value' => '404', 'pesan' => 'Pohon tidak ditemukan'], 404);
    }
    // Membekukan hanya relevan utk pohon yang statusnya masih tersedia; pohon
    // teradopsi/dipesan tidak diubah agar statusnya tidak tercampur. Pohon yang
    // sudah beku tetap boleh dibekukan ulang (idempoten).
    if ($beku === 'yes' && $p->adopted !== 'available') {
      return response()->json([
        'value' => '409',
        'pesan' => 'Pohon sudah diadopsi/dipesan — tidak bisa dibekukan',
      ], 409);
    }
    $alasan = null;
    $sampai = null;
    if ($beku === 'yes') {
      [$alasan, $sampai, $err] = $this->validasiBeku($request);
      if ($err) return $err;
    }
    $p->beku = $beku;
    $p->beku_alasan = $alasan;
    $p->beku_sampai = $sampai;
    $p->update();
    return response()->json([
      'value' => '200',
      'beku' => $beku,
      'pesan' => $beku === 'yes'
        ? 'Pohon dibekukan — tetap tampil tapi tidak bisa diadopsi.'
        : 'Pohon diaktifkan kembali.',
    ]);
  }

  // Bekukan / aktifkan satu pohon (menu Data Pohon).
  public function bekukanpohon(Request $request){
    return $this->ubahBekuPohon($request);
  }

  // Bekukan beberapa pohon sekaligus (pilih-banyak / menu Pembekuan Pohon).
  // Saat beku=no dipakai juga untuk membuka pembekuan beberapa pohon.
  public function bekukanpohonbanyak(Request $request){
    $beku = strtolower(trim((string) $request->input('beku', 'yes'))) === 'yes' ? 'yes' : 'no';
    $codes = $request->input('idpohon');
    if (is_string($codes)) {
      $codes = array_map('trim', explode(',', $codes));
    }
    if (!is_array($codes)) $codes = [];
    $codes = array_values(array_unique(array_filter($codes, function ($c) {
      return is_string($c) && trim($c) !== '';
    })));
    if (count($codes) === 0) {
      return response()->json(['value' => '400', 'pesan' => 'Pilih minimal satu pohon'], 400);
    }

    $alasan = null;
    $sampai = null;
    if ($beku === 'yes') {
      [$alasan, $sampai, $err] = $this->validasiBeku($request);
      if ($err) return $err;
    }

    $jumlah = 0;
    $dilewati = 0;
    foreach ($codes as $code) {
      $p = Pohon::where('idpohon', $code)->first();
      if (!$p) { $dilewati++; continue; }
      if ($beku === 'yes' && $p->adopted !== 'available') { $dilewati++; continue; }
      $p->beku = $beku;
      $p->beku_alasan = $alasan;
      $p->beku_sampai = $sampai;
      $p->update();
      $jumlah++;
    }

    return response()->json([
      'value' => '200',
      'beku' => $beku,
      'jumlah' => $jumlah,
      'dilewati' => $dilewati,
      'pesan' => $beku === 'yes'
        ? "{$jumlah} pohon dibekukan — tetap tampil tapi tidak bisa diadopsi."
        : "{$jumlah} pohon diaktifkan kembali.",
    ]);
  }

  // Bekukan / aktifkan SEMUA pohon tersedia di satu lokasi desa sekaligus
  // (menu Data Lokasi). Saat membekukan hanya pohon 'available' yang disentuh;
  // saat mengaktifkan, semua pohon di desa itu dibersihkan.
  public function bekukandesa(Request $request){
    $desa = trim((string) $request->input('desa'));
    if ($desa === '') {
      return response()->json(['value' => '400', 'pesan' => 'Desa wajib diisi'], 400);
    }
    $beku = strtolower(trim((string) $request->input('beku', 'yes'))) === 'yes' ? 'yes' : 'no';

    $alasan = null;
    $sampai = null;
    if ($beku === 'yes') {
      [$alasan, $sampai, $err] = $this->validasiBeku($request);
      if ($err) return $err;
    }

    $q = Pohon::whereIn('desa', $this->variasiDesa($desa));
    if ($beku === 'yes') {
      $q->where('adopted', 'available');
    }
    $jumlah = (int) $q->count();
    $q->update([
      'beku' => $beku,
      'beku_alasan' => $alasan,
      'beku_sampai' => $sampai,
    ]);
    return response()->json([
      'value' => '200',
      'beku' => $beku,
      'jumlah' => $jumlah,
      'pesan' => $beku === 'yes'
        ? "{$jumlah} pohon di lokasi ini dibekukan — tetap tampil tapi tidak bisa diadopsi."
        : "{$jumlah} pohon di lokasi ini diaktifkan kembali.",
    ]);
  }

  // ===== Pengajuan pembekuan oleh pengelola desa =====

  // Desa yang dikelola member (kolom desa.admin_desa = id member).
  private function desaPengelola($idmember){
    return Desa::where('admin_desa', $idmember)->pluck('nama');
  }

  // Kolom data_pohon.desa berisi desa.nama ATAU desa.label (mis. "Rantau
  // Kermas" vs "rantaukermas"). Semua bentuk nama satu desa dikumpulkan agar
  // pencocokan tidak bergantung pada bentuk yang tersimpan.
  private function kunciDesa($v){
    return preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $v)));
  }

  private function variasiDesa($desa){
    $desa = trim((string) $desa);
    $kunci = $this->kunciDesa($desa);
    $hasil = [$desa];
    if ($kunci !== '') {
      foreach (Desa::select('nama', 'label')->get() as $d) {
        if ($this->kunciDesa($d->nama) === $kunci || $this->kunciDesa($d->label) === $kunci) {
          $hasil[] = trim((string) $d->nama);
          $hasil[] = trim((string) $d->label);
        }
      }
    }
    return array_values(array_unique(array_filter($hasil, fn ($x) => $x !== '')));
  }

  private function samaDesa($nilai, array $variasi){
    $k = $this->kunciDesa($nilai);
    if ($k === '') return false;
    foreach ($variasi as $v) {
      if ($this->kunciDesa($v) === $k) return true;
    }
    return false;
  }

  private function adminUtamaIds(){
    return Member::where('admin', 1)->pluck('id');
  }

  // Jalankan pembekuan sesuai pengajuan: tipe desa (semua pohon tersedia)
  // atau pohon tertentu (CSV kode). Mengembalikan [jumlah, dilewati].
  private function jalankanPembekuan($tipe, $desa, $csv, $alasan, $sampai){
    $jumlah = 0;
    $dilewati = 0;
    $variasi = $this->variasiDesa($desa);
    if ($tipe === 'desa') {
      $jumlah = (int) Pohon::whereIn('desa', $variasi)->where('adopted', 'available')
        ->update(['beku' => 'yes', 'beku_alasan' => $alasan, 'beku_sampai' => $sampai]);
      return [$jumlah, $dilewati];
    }
    $codes = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $csv)))));
    foreach ($codes as $code) {
      $p = Pohon::where('idpohon', $code)->first();
      if (!$p || $p->adopted !== 'available' || !$this->samaDesa($p->desa, $variasi)) { $dilewati++; continue; }
      $p->beku = 'yes';
      $p->beku_alasan = $alasan;
      $p->beku_sampai = $sampai;
      $p->update();
      $jumlah++;
    }
    return [$jumlah, $dilewati];
  }

  // Pengelola desa mengajukan pembekuan — menunggu persetujuan admin utama.
  public function ajukanbeku(Request $request){
    $idmember = (int) $request->input('idmember');
    $tipe = trim((string) $request->input('tipe', 'pohon')) === 'desa' ? 'desa' : 'pohon';
    $desa = trim((string) $request->input('desa'));
    $alasan = mb_substr(trim((string) $request->input('alasan')), 0, 255);
    $hari = max(0, (int) $request->input('hari', 0));

    $m = Member::find($idmember);
    if (!$m || (int) $m->admin !== 2) {
      return response()->json(['value' => '403', 'pesan' => 'Hanya pengelola desa yang bisa mengajukan'], 403);
    }
    $desasSaya = $this->desaPengelola($idmember);
    if ($desasSaya->isEmpty()) {
      return response()->json(['value' => '403', 'pesan' => 'Anda belum ditugaskan mengelola desa'], 403);
    }
    $variasi = $this->variasiDesa($desa);
    $desaKelola = $desa === '' ? null : $desasSaya->first(fn ($d) => $this->samaDesa($d, $variasi));
    if ($desaKelola === null) {
      return response()->json(['value' => '403', 'pesan' => 'Desa bukan dalam pengelolaan Anda'], 403);
    }
    // Simpan dengan nama resmi (desa.nama) apa pun bentuk yang dikirim.
    $desa = $desaKelola;
    if ($alasan === '') {
      return response()->json(['value' => '400', 'pesan' => 'Alasan pembekuan wajib diisi'], 400);
    }
    if ($hari > 3650) {
      return response()->json(['value' => '400', 'pesan' => 'Durasi maksimal 3650 hari'], 400);
    }

    $csv = null;
    if ($tipe === 'pohon') {
      $codes = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $request->input('idpohon'))))));
      if (count($codes) === 0) {
        return response()->json(['value' => '400', 'pesan' => 'Pilih minimal satu pohon'], 400);
      }
      foreach ($codes as $code) {
        $p = Pohon::where('idpohon', $code)->first();
        if (!$p || !$this->samaDesa($p->desa, $variasi)) {
          return response()->json(['value' => '404', 'pesan' => "Pohon {$code} tidak ada di desa ini"], 404);
        }
        if ($p->adopted !== 'available') {
          return response()->json(['value' => '409', 'pesan' => "Pohon {$code} sudah diadopsi/dipesan"], 409);
        }
      }
      $csv = implode(',', $codes);
    }

    // Tolak pengajuan ganda untuk desa yang sama yang masih menunggu.
    $duplikat = PengajuanBeku::whereIn('desa', $variasi)
      ->where('status', 'menunggu')
      ->when($tipe === 'pohon', function ($q) use ($csv) {
        $q->where(function ($qq) use ($csv) {
          $qq->where('idpohon', $csv)->orWhere('tipe', 'desa');
        });
      })
      ->exists();
    if ($duplikat) {
      return response()->json(['value' => '409', 'pesan' => 'Ada pengajuan serupa yang masih menunggu persetujuan'], 409);
    }

    $a = new PengajuanBeku();
    $a->desa = $desa;
    $a->idpohon = $tipe === 'pohon' ? $csv : null;
    $a->tipe = $tipe;
    $a->alasan = $alasan;
    $a->hari = $hari;
    $a->diajukan = $idmember;
    $a->status = 'menunggu';
    $a->save();

    $pesan = "Pengajuan pembekuan pohon desa {$desa} oleh {$m->name} menunggu persetujuan Anda.";
    foreach ($this->adminUtamaIds() as $aid) {
      $n = new Pesan();
      $n->idmember = $aid;
      $n->pesan = $pesan;
      $n->pesan_en = $pesan;
      $n->link = '/admin/pohon/beku';
      $n->status = 'noread';
      $n->save();
      $this->kirimPush($aid, 'Pengajuan Pembekuan', $pesan);
    }

    return response()->json([
      'value' => '200',
      'id' => $a->id,
      'pesan' => "Pengajuan pembekuan desa {$desa} terkirim — menunggu persetujuan admin utama.",
    ]);
  }

  // Daftar pengajuan pembekuan: admin utama = semua, pengelola = miliknya.
  public function getpengajuanbeku(Request $request){
    $idmember = (int) $request->input('idmember');
    $m = Member::find($idmember);
    if (!$m) {
      return response()->json([], 404);
    }
    $q = PengajuanBeku::leftJoin('member as pj', 'pj.id', '=', 'pengajuan_beku.diajukan')
      ->leftJoin('member as pr', 'pr.id', '=', 'pengajuan_beku.diproses')
      ->orderByDesc('pengajuan_beku.id')
      ->limit(200);
    if ((int) $m->admin !== 1) {
      $q->where('pengajuan_beku.diajukan', $idmember);
    }
    $out = [];
    foreach ($q->get([
      'pengajuan_beku.*', 'pj.name as nama_pengaju', 'pr.name as nama_proses',
    ]) as $r) {
      $out[] = [
        'id' => $r->id,
        'desa' => $r->desa,
        'idpohon' => $r->idpohon,
        'tipe' => $r->tipe,
        'alasan' => $r->alasan,
        'hari' => (int) $r->hari,
        'status' => $r->status,
        'catatan' => $r->catatan,
        'nama_pengaju' => $r->nama_pengaju,
        'nama_proses' => $r->nama_proses,
        'created_at' => $r->created_at ? $r->created_at->format('Y-m-d H:i') : null,
        'processed_at' => $r->processed_at ? $r->processed_at->format('Y-m-d H:i') : null,
      ];
    }
    return response()->json($out);
  }

  // Admin utama menyetujui pengajuan → pembekuan langsung dijalankan.
  public function setujuibeku(Request $request){
    $idadmin = (int) $request->input('idadmin');
    $admin = Member::find($idadmin);
    if (!$admin || (int) $admin->admin !== 1) {
      return response()->json(['value' => '403', 'pesan' => 'Hanya admin utama yang bisa menyetujui'], 403);
    }
    $a = PengajuanBeku::find($request->input('id'));
    if (!$a) {
      return response()->json(['value' => '404', 'pesan' => 'Pengajuan tidak ditemukan'], 404);
    }
    if ($a->status !== 'menunggu') {
      return response()->json(['value' => '409', 'pesan' => 'Pengajuan sudah diproses'], 409);
    }
    $sampai = $a->hari > 0 ? date('Y-m-d', strtotime("+{$a->hari} days")) : null;
    [$jumlah, $dilewati] = $this->jalankanPembekuan($a->tipe, $a->desa, $a->idpohon, $a->alasan, $sampai);

    $a->status = 'disetujui';
    $a->diproses = $idadmin;
    $a->processed_at = now();
    $a->save();

    $pesan = "Pengajuan pembekuan pohon desa {$a->desa} Anda disetujui — {$jumlah} pohon dibekukan."
      . ($dilewati > 0 ? " {$dilewati} pohon dilewati karena tidak tersedia." : "");
    $n = new Pesan();
    $n->idmember = $a->diajukan;
    $n->pesan = $pesan;
    $n->pesan_en = $pesan;
    $n->link = '/admin/pohon/beku';
    $n->status = 'noread';
    $n->save();
    $this->kirimPush($a->diajukan, 'Pengajuan Disetujui', $pesan);

    return response()->json([
      'value' => '200',
      'jumlah' => $jumlah,
      'dilewati' => $dilewati,
      'pesan' => $pesan,
    ]);
  }

  // Admin utama menolak pengajuan (catatan opsional, dikirim ke pengaju).
  public function tolakbeku(Request $request){
    $idadmin = (int) $request->input('idadmin');
    $admin = Member::find($idadmin);
    if (!$admin || (int) $admin->admin !== 1) {
      return response()->json(['value' => '403', 'pesan' => 'Hanya admin utama yang bisa memproses'], 403);
    }
    $a = PengajuanBeku::find($request->input('id'));
    if (!$a) {
      return response()->json(['value' => '404', 'pesan' => 'Pengajuan tidak ditemukan'], 404);
    }
    if ($a->status !== 'menunggu') {
      return response()->json(['value' => '409', 'pesan' => 'Pengajuan sudah diproses'], 409);
    }
    $catatan = mb_substr(trim((string) $request->input('catatan')), 0, 255);
    $a->status = 'ditolak';
    $a->catatan = $catatan !== '' ? $catatan : null;
    $a->diproses = $idadmin;
    $a->processed_at = now();
    $a->save();

    $pesan = "Pengajuan pembekuan pohon desa {$a->desa} Anda ditolak."
      . ($catatan !== '' ? " Catatan: {$catatan}" : "");
    $n = new Pesan();
    $n->idmember = $a->diajukan;
    $n->pesan = $pesan;
    $n->pesan_en = $pesan;
    $n->link = '/admin/pohon/beku';
    $n->status = 'noread';
    $n->save();
    $this->kirimPush($a->diajukan, 'Pengajuan Ditolak', $pesan);

    return response()->json(['value' => '200', 'pesan' => 'Pengajuan ditolak.']);
  }

  // Pesan pohon untuk pemesan tertentu (admin). Status menjadi 'reserved'
  // dengan penanda reserved_admin sehingga pengunjung tidak bisa mengadopsi.
  public function pesanpohonadmin(Request $request){
    $idpohon = trim((string) $request->input('idpohon'));
    $nama = mb_substr(trim((string) $request->input('nama')), 0, 255);
    if ($idpohon === '' || $nama === '') {
      return response()->json(['value' => '400', 'pesan' => 'Kode pohon dan nama pemesan wajib diisi'], 400);
    }
    $p = Pohon::where('idpohon', $idpohon)->first();
    if (!$p) {
      return response()->json(['value' => '404', 'pesan' => 'Pohon tidak ditemukan'], 404);
    }
    if (!$this->pohonBisaDiadopsi($p)) {
      $pesan = $p->adopted === 'reserved'
        ? 'Pohon sudah dipesan'
        : ($p->adopted === 'adopted'
          ? 'Pohon sudah diadopsi'
          : 'Pohon sedang dibekukan');
      return response()->json(['value' => '409', 'pesan' => $pesan], 409);
    }
    $p->adopted = 'reserved';
    $p->reserved_admin = 1;
    $p->reserved_name = $nama;
    $p->reserved_at = now();
    $p->tgl_pesan = date('Y-m-d');
    $p->update();
    return response()->json([
      'value' => '200',
      'pesan' => "Pohon {$p->idpohon} dipesan untuk {$nama} — tidak bisa diadopsi pengunjung.",
    ]);
  }

  // Batalkan reservasi admin → pohon kembali tersedia. Order/invoice admin
  // yang belum diverifikasi ikut dibersihkan (baris Dataadopsi dihapus;
  // Confirmasi dibatalkan bila tanpa baris tersisa).
  public function batalpesanpohonadmin(Request $request){
    $idpohon = trim((string) $request->input('idpohon'));
    $p = Pohon::where('idpohon', $idpohon)->first();
    if (!$p) {
      return response()->json(['value' => '404', 'pesan' => 'Pohon tidak ditemukan'], 404);
    }
    if ((int) ($p->reserved_admin ?? 0) !== 1) {
      return response()->json(['value' => '409', 'pesan' => 'Pohon ini bukan reservasi admin'], 409);
    }
    $p->adopted = 'available';
    $p->reserved_admin = 0;
    $p->reserved_name = null;
    $p->reserved_at = null;
    $p->tgl_pesan = null;
    $p->update();

    $adopsiRows = Dataadopsi::where('idpohon', $idpohon)->where('admin', 1)->get();
    foreach ($adopsiRows as $a) {
      $konf = Confirmasi::where('invoice', $a->invoice)
        ->where('methode', 'Admin')
        ->where('confirmation', 'no')
        ->first();
      if (!$konf) continue; // order sudah diverifikasi/batal — jangan disentuh
      Fototaging::where('idadopsi', $a->id)->delete();
      Pembayarantagging::where('idadopsi', $a->id)->delete();
      $a->delete();
      if (Dataadopsi::where('invoice', $a->invoice)->count() === 0) {
        $konf->confirmation = 'cancel';
        $konf->confirmationBy = 'admin';
        $konf->update();
      }
    }

    return response()->json(['value' => '200', 'pesan' => 'Reservasi dibatalkan — pohon kembali tersedia.']);
  }

  // Pesan BANYAK pohon untuk admin sekaligus dan LANGSUNG menjadi
  // order/invoice: satu Confirmasi (methode='Admin', confirmation='no') +
  // satu baris Dataadopsi per pohon, sehingga muncul di Verifikasi
  // Pembayaran dan mengikuti alur bayar → verifikasi → sertifikat seperti
  // order pengunjung. Marker methode='Admin' juga mengecualikan pesanan
  // admin dari kedaluwarsa pembayaran 24 jam otomatis.
  public function pesanpohonadminbanyak(Request $request){
    $this->bukaBekuKedaluwarsa();

    $kodeList = collect(preg_split('/[\s,]+/', trim((string) $request->input('idpohon'))))
      ->map(fn ($c) => trim($c))
      ->filter()
      ->unique()
      ->values();
    $idMember = (int) $request->input('idmember', 0);
    $namaOverride = mb_substr(trim((string) $request->input('nama')), 0, 255);
    $emailOverride = mb_substr(trim((string) $request->input('email')), 0, 255);
    $dur = max(1, min(10, (int) $request->input('dur', 1)));
    if ($kodeList->isEmpty() || $idMember <= 0) {
      return response()->json(['value' => '400', 'pesan' => 'Kode pohon dan akun pemesan wajib dipilih'], 400);
    }

    $member = Member::find($idMember);
    if (!$member) {
      return response()->json(['value' => '404', 'pesan' => 'Akun pemesan tidak ditemukan'], 404);
    }
    $nama = $namaOverride !== '' ? $namaOverride : (string) $member->name;
    $email = $emailOverride !== '' ? $emailOverride : (string) ($member->emaile ?? '');
    $nama = mb_substr($nama, 0, 255);

    // Validasi dulu semua pohon — satu pun tak bisa dipesan → dikumpulkan
    // sebagai dilewati, bukan gagal total.
    $pohonOk = [];
    $gagal = [];
    foreach ($kodeList as $kode) {
      $p = Pohon::where('idpohon', $kode)->first();
      if (!$p || !$this->pohonBisaDiadopsi($p)) {
        $gagal[] = $kode;
        continue;
      }
      $pohonOk[] = $p;
    }
    if (count($pohonOk) === 0) {
      return response()->json(
        ['value' => '409', 'pesan' => 'Tidak ada pohon yang bisa dipesan — sudah diadopsi, dipesan, atau dibekukan: ' . implode(', ', $gagal)],
        409,
      );
    }

    $tanggal = date('Y-m-d');
    $total = 0;
    foreach ($pohonOk as $p) {
      $total += ((int) ($p->harga ?? 0)) * $dur;
    }

    DB::beginTransaction();
    try {
      $invoice = $this->buatInvoiceAcak();
      $konf = new Confirmasi();
      $konf->invoice = $invoice;
      $konf->tgl_pesan = $tanggal;
      $konf->idpengasuh = $idMember; // akun pemesan yang ditunjuk admin
      $konf->name = $nama;
      $konf->email = $email;
      $konf->methode = 'Admin';
      $konf->cur = 'IDR';
      $konf->price = $total;
      $konf->tanggal = $tanggal;
      $konf->jml_pohon = count($pohonOk);
      $konf->confirmation = 'no';
      $konf->foto = null;
      $konf->save();

      foreach ($pohonOk as $p) {
        $adopsi = new Dataadopsi();
        $adopsi->idpohon = $p->idpohon;
        $adopsi->desa = $p->desa;
        $adopsi->pengasuh = $idMember;
        $adopsi->nama = $nama;
        $adopsi->price = ((int) ($p->harga ?? 0)) * $dur;
        $adopsi->cur = 'IDR';
        $adopsi->methode = 'Transfer';
        $adopsi->tgl_adopt = $tanggal;
        $adopsi->gfrom = 0;
        $adopsi->certnum = '';
        $adopsi->memo = '';
        $adopsi->admin = 1; // penanda baris dibuat via reservasi admin
        $adopsi->proses = 1;
        $adopsi->invoice = $invoice;
        $adopsi->dur = $dur;
        $adopsi->tgl_exp = date('Y-m-d', strtotime("+{$dur} year", strtotime($tanggal)));
        $adopsi->save();

        $p->adopted = 'reserved';
        $p->reserved_admin = 1;
        $p->reserved_name = $nama;
        $p->reserved_at = now();
        $p->tgl_pesan = $tanggal;
        $p->update();
      }
      DB::commit();
    } catch (\Throwable $e) {
      DB::rollBack();
      Log::error('pesanpohonadminbanyak gagal: ' . $e->getMessage());
      return response()->json(['value' => '500', 'pesan' => 'Gagal membuat pesanan: ' . $e->getMessage()], 500);
    }

    // Beri tahu akun pemesan yang ditunjuk admin agar ia bisa upload bukti
    // pembayaran (via app/web dashboard) — pohon dipesan atas namanya.
    try {
      $pesan = new Pesan();
      $pesan->idmember = $idMember;
      $pesan->pesan = "Admin membuat pesanan untuk Anda: " . count($pohonOk) . " pohon (invoice {$invoice}). Silakan upload bukti pembayaran.";
      $pesan->pesan_en = "Admin created an order for you: " . count($pohonOk) . " trees (invoice {$invoice}). Please upload your payment proof.";
      $pesan->link = '/dashboard';
      $pesan->status = "noread";
      $pesan->save();
      $this->kirimPush($idMember, 'Pesanan dari Admin', "Admin membuat pesanan untuk Anda — invoice {$invoice}.");
    } catch (\Throwable $e) {
      Log::error('notifikasi pesanpohonadminbanyak gagal: ' . $e->getMessage());
    }

    return response()->json([
      'value' => '200',
      'invoice' => $invoice,
      'id' => $konf->id,
      'jumlah' => count($pohonOk),
      'dilewati' => count($gagal),
      'total' => $total,
      'pesan' => count($pohonOk) . ' pohon dipesan untuk ' . $nama . ' — invoice ' . $invoice,
    ]);
  }

  public function register (Request $request){
    $name = trim((string)$request->input('name'));
    $emaile = strtolower(trim((string)$request->input('emaile')));
    $passe = (string)$request->input('passe');
    // value tetap 0 agar app (mencek value==0) tidak menganggap sukses.
    if ($name === '' || $emaile === '' || $passe === '') {
      return response()->json(['message' => 'Nama, email, dan kata sandi wajib diisi', 'value' => 0]);
    }
    if (!filter_var($emaile, FILTER_VALIDATE_EMAIL)) {
      return response()->json(['message' => 'Format email tidak valid', 'value' => 0]);
    }
    if (strlen($passe) < 6) {
      return response()->json(['message' => 'Kata sandi minimal 6 karakter', 'value' => 0]);
    }
    // Domain tanpa record MX hampir pasti email palsu (mis. dayat@11.com).
    if (!checkdnsrr(substr(strrchr($emaile, '@'), 1), 'MX')) {
      return response()->json(['message' => 'Domain email tidak valid atau tidak aktif', 'value' => 0]);
    }
    $data=new Member();
    $cekemail= Member::where('emaile',$emaile)->first();
    if($cekemail){
      return response()->json(
        [
          'message'=> 'Email Existing',
          'value'=>0
        ]
        );
    }else{
      $tanggal=Date('Y-m-d');
      $data->tanggal=$tanggal;
      $data->name=$name;
      $data->emaile=$emaile;
      $data->hp=$request->input('hp');
      //$data->address=$request->input('address');
     // $data->passe=Hash::make($request->input('passe'));
      $data->passe=md5(sha1($passe));
      $data->count=0;
      $data->admin=0;
      $data->confirmed="no";
      $data->tampil="yes";
      $data->status="Member";
      //$data->website=$request->input('website');
      $data->mati=0;
      $data->coba=0;
      $data->kode='';

      $data->foto='';
      $data->tentang='';
      $data->job='';
      $data->id_token=$request->id_token;
      $data->save();
      // Kirim email verifikasi (fail-soft — ada jalur kirim ulang di /masuk).
      $this->kirimEmailVerifikasiKe($data);
      return response()->json(
        [
          'message'=> 'Registration Success',
          'value'=>1
        ]
        );

    }


  }

  // Klik link verifikasi dari email: tandai confirmed='yes'. GET supaya link
  // bisa dibuka langsung; halaman web /verifikasi yang memanggil endpoint ini.
  public function verifikasiemail(Request $request){
    $token = (string)$request->query('token', '');
    $row = $token === '' ? null : DB::table('email_tokens')
      ->where('jenis', 'verify')
      ->where('token_hash', hash('sha256', $token))
      ->first();
    if (!$row) {
      return response()->json(['value' => '0', 'pesan' => 'Token tidak dikenal atau sudah dipakai']);
    }
    if (strtotime((string)$row->created_at) < time() - 24 * 3600) {
      DB::table('email_tokens')->where('id', $row->id)->delete();
      return response()->json(['value' => '0', 'pesan' => 'Token kedaluwarsa — silakan kirim ulang email verifikasi']);
    }
    DB::table('member')->where('emaile', $row->email)->update(['confirmed' => 'yes']);
    // Buat token sumber_info (1x pakai) untuk layar "dari mana Anda tahu Pohon Asuh?"
    $sumberToken = bin2hex(random_bytes(16));
    DB::table('email_tokens')->insert([
      'email' => $row->email,
      'jenis' => 'sumber',
      'token_hash' => hash('sha256', $sumberToken),
      'created_at' => now(),
    ]);
    DB::table('email_tokens')->where('id', $row->id)->delete();
    return response()->json(['value' => '1', 'pesan' => 'Silakan pilih dari mana Anda tahu Pohon Asuh', 'sumber_token' => $sumberToken]);
  }

  public function kirimulangverifikasi(Request $request){
    $emaile = strtolower(trim((string)$request->input('emaile')));
    $generik = ['value' => '1', 'pesan' => 'Jika email terdaftar dan belum terverifikasi, email verifikasi telah dikirim'];
    if (!filter_var($emaile, FILTER_VALIDATE_EMAIL)) {
      return response()->json(['value' => '0', 'pesan' => 'Format email tidak valid']);
    }
    $m = Member::where('emaile', $emaile)->first();
    // Anti-enumerasi: email tak dikenal / sudah terverifikasi dibalas sukses
    // generik tanpa mengirim apa pun.
    if (!$m || $m->confirmed === 'yes') {
      return response()->json($generik);
    }
    $akhir = DB::table('email_tokens')->where(['email' => $emaile, 'jenis' => 'verify'])->max('created_at');
    if ($akhir && strtotime((string)$akhir) > time() - 60) {
      return response()->json(['value' => '0', 'pesan' => 'Tunggu 1 menit sebelum mengirim ulang email']);
    }
    $this->kirimEmailVerifikasiKe($m);
    return response()->json($generik);
  }

  // Minta kode OTP reset (6 digit, berlaku 10 menit). Respons selalu generik
  // — tidak membocorkan email mana yang terdaftar (anti-enumerasi).
  public function lupapassword(Request $request){
    $emaile = strtolower(trim((string)$request->input('emaile')));
    $generik = ['value' => '1', 'pesan' => 'Jika email terdaftar, kode reset telah dikirim ke email Anda'];
    if (!filter_var($emaile, FILTER_VALIDATE_EMAIL)) {
      return response()->json($generik);
    }
    $m = Member::where('emaile', $emaile)->first();
    if (!$m) {
      return response()->json($generik);
    }
    $akhir = DB::table('email_tokens')->where(['email' => $emaile, 'jenis' => 'reset'])->max('created_at');
    if ($akhir && strtotime((string)$akhir) > time() - 60) {
      return response()->json($generik);
    }
    $kode = $this->buatOtpReset($emaile);
    $this->kirimEmailResend(
      $emaile,
      'Kode Reset Kata Sandi — Pohon Asuh',
      $this->templateEmailOtp(
        'Kode Reset Kata Sandi',
        'Halo '.htmlspecialchars($m->name, ENT_QUOTES, 'UTF-8').', kami menerima permintaan reset kata sandi untuk akun Anda. Masukkan kode berikut pada halaman reset kata sandi:',
        $kode,
        'Kode berlaku 10 menit dan hanya bisa dipakai sekali. Jangan bagikan kode ini kepada siapa pun, termasuk pihak yang mengaku dari Pohon Asuh. Jika bukan Anda yang meminta, abaikan email ini — kata sandi Anda tidak berubah.'
      )
    );
    return response()->json($generik);
  }

  // ===== 2FA login untuk admin/mitra (OTP email, jenis login2fa) =====
  public function kirimotplogin(Request $request){
    $emaile = strtolower(trim((string)$request->input('emaile')));
    if (!filter_var($emaile, FILTER_VALIDATE_EMAIL)) {
      return response()->json(['value' => '0', 'pesan' => 'Email tidak valid']);
    }
    $m = Member::where('emaile', $emaile)->first();
    if (!$m) {
      return response()->json(['value' => '0', 'pesan' => 'Akun tidak ditemukan']);
    }
    $akhir = DB::table('email_tokens')->where(['email' => $emaile, 'jenis' => 'login2fa'])->max('created_at');
    if ($akhir && strtotime((string)$akhir) > time() - 60) {
      return response()->json(['value' => '1', 'pesan' => 'Kode sudah dikirim, tunggu sebentar sebelum meminta ulang.']);
    }
    $kode = $this->buatOtpReset($emaile, 'login2fa');
    $this->kirimEmailResend(
      $emaile,
      'Kode Verifikasi Login — Pohon Asuh',
      $this->templateEmailOtp(
        'Verifikasi Login 2 Langkah',
        'Halo '.htmlspecialchars((string)$m->name, ENT_QUOTES, 'UTF-8').', masukkan kode berikut untuk menyelesaikan proses login Anda.',
        $kode,
        'Kode berlaku 10 menit, hanya bisa dipakai sekali, dan maksimal 5 kali percobaan salah. Jangan bagikan kode ini kepada siapa pun.'
      )
    );
    return response()->json(['value' => '1', 'pesan' => 'Kode OTP telah dikirim ke email Anda']);
  }

  public function verifikasiotplogin(Request $request){
    $emaile = strtolower(trim((string)$request->input('emaile', '')));
    $kode = trim((string)$request->input('kode', ''));
    if (!filter_var($emaile, FILTER_VALIDATE_EMAIL) || !preg_match('/^[0-9]{6}$/', $kode)) {
      return response()->json(['value' => '0', 'pesan' => 'Kode tidak valid']);
    }
    $row = DB::table('email_tokens')->where(['email' => $emaile, 'jenis' => 'login2fa'])->first();
    if (!$row) {
      return response()->json(['value' => '0', 'pesan' => 'Kode tidak dikenal atau sudah dipakai — minta kode baru']);
    }
    if (strtotime((string)$row->created_at) < time() - 600) {
      DB::table('email_tokens')->where('id', $row->id)->delete();
      return response()->json(['value' => '0', 'pesan' => 'Kode kedaluwarsa — minta kode baru']);
    }
    if ((int)$row->attempts >= 5) {
      DB::table('email_tokens')->where('id', $row->id)->delete();
      return response()->json(['value' => '0', 'pesan' => 'Terlalu banyak percobaan salah — minta kode baru']);
    }
    $hash = hash('sha256', $emaile . '|login2fa|' . $kode . '|' . env('APP_KEY'));
    if (!hash_equals((string)$row->token_hash, $hash)) {
      DB::table('email_tokens')->where('id', $row->id)->increment('attempts');
      return response()->json(['value' => '0', 'pesan' => 'Kode OTP salah']);
    }
    DB::table('email_tokens')->where('id', $row->id)->delete();
    return response()->json(['value' => '1', 'pesan' => 'Verifikasi berhasil']);
  }

  // Set kata sandi baru dengan OTP: {emaile, kode, passe}. Kode salah maksimal
  // 5x (token dihapus setelahnya), kedaluwarsa 10 menit, sekali pakai.
  public function resetpassword(Request $request){
    $emaile = strtolower(trim((string)$request->input('emaile', '')));
    $kode = trim((string)$request->input('kode', ''));
    $passe = (string)$request->input('passe', '');
    if ($emaile === '' || strlen($kode) !== 6 || !ctype_digit($kode)) {
      return response()->json(['value' => '0', 'pesan' => 'Kode tidak valid']);
    }
    $row = DB::table('email_tokens')->where(['email' => $emaile, 'jenis' => 'reset'])->first();
    if (!$row) {
      return response()->json(['value' => '0', 'pesan' => 'Kode tidak dikenal atau sudah dipakai — silakan minta kode baru']);
    }
    if (strtotime((string)$row->created_at) < time() - 600) {
      DB::table('email_tokens')->where('id', $row->id)->delete();
      return response()->json(['value' => '0', 'pesan' => 'Kode kedaluwarsa — silakan minta kode baru']);
    }
    if ((int)$row->attempts >= 5) {
      DB::table('email_tokens')->where('id', $row->id)->delete();
      return response()->json(['value' => '0', 'pesan' => 'Terlalu banyak percobaan salah — silakan minta kode baru']);
    }
    $hash = hash('sha256', $emaile . '|reset|' . $kode . '|' . env('APP_KEY'));
    if (!hash_equals((string)$row->token_hash, $hash)) {
      DB::table('email_tokens')->where('id', $row->id)->increment('attempts');
      return response()->json(['value' => '0', 'pesan' => 'Kode OTP salah']);
    }
    if (strlen($passe) < 6) {
      return response()->json(['value' => '0', 'pesan' => 'Kata sandi minimal 6 karakter']);
    }
    // Hash legacy md5(sha1) — sama dengan register/loginuser.
    DB::table('member')->where('emaile', $row->email)->update(['passe' => md5(sha1($passe))]);
    DB::table('email_tokens')->where('id', $row->id)->delete();
    return response()->json(['value' => '1', 'pesan' => 'Kata sandi berhasil diubah. Silakan masuk.']);
  }



  public function getketegori_service (){
      $data= Kategori_service::all();
      if(count($data)>0){
        $items = array();
        foreach ($data as $k) {
          $b['id'] = $k->id;
          $b['name'] = $k->name;
                 
  
          array_push($items, $b);
        }
        return response()->json($items);
      }else {
        $items = array();
        array_push($items);
        return response()->json($items);
      }

  }



  private function loginLockCek($kunci){
    $row=DB::table('login_attempts')->where('kunci',$kunci)->first();
    if (!$row || !$row->locked_until) return null;
    $sisa=strtotime((string)$row->locked_until)-time();
    if ($sisa>0) {
      $menit=max(1,(int)ceil($sisa/60));
      return response()->json([
        'message'=>'Terlalu banyak percobaan login. Coba lagi dalam '.$menit.' menit.',
        'value'=>'205',
      ], 429);
    }
    DB::table('login_attempts')->where('kunci',$kunci)->update(['locked_until'=>null,'attempts'=>0]);
    return null;
  }

  private function loginLockGagal($kunci){
    $row=DB::table('login_attempts')->where('kunci',$kunci)->first();
    $attempts=$row ? (int)$row->attempts+1 : 1;
    $locked=false;
    $pesan='User Name & Password not Matchs';
    if ($attempts>=3) {
      $locked=true;
      DB::table('login_attempts')->updateOrInsert(
        ['kunci'=>$kunci],
        ['attempts'=>0,'locked_until'=>now()->addMinutes(5),'updated_at'=>now(),'created_at'=>$row ? $row->created_at : now()]
      );
      $pesan='Terlalu banyak percobaan login. Coba lagi dalam 5 menit.';
    } else {
      DB::table('login_attempts')->updateOrInsert(
        ['kunci'=>$kunci],
        ['attempts'=>$attempts,'locked_until'=>null,'updated_at'=>now(),'created_at'=>$row ? $row->created_at : now()]
      );
    }
    return response()->json(['message'=>$pesan,'value'=>'205'], $locked ? 429 : 200);
  }

  private function loginLockBersih($kunci){
    DB::table('login_attempts')->where('kunci',$kunci)->update(['attempts'=>0,'locked_until'=>null]);
  }

  public function loginuser(Request $request){
    $email=$request->input('emaile');
    $password=$request->input('passe');
    $id_token=$request->input('id_token');
    $buatpassword =md5( sha1($request->input('passe')) );
    // Akun hasil migrasi lama ada yang menyimpan md5(password) polos,
    // bukan md5(sha1(password)). Terima keduanya agar tidak perlu reset massal.
    $passwordLama = md5((string)$password);
    $kunciLogin = strtolower(trim((string)$email));
    if ($kunciLogin === '') $kunciLogin = 'unknown';
    if ($lockRes = $this->loginLockCek($kunciLogin)) return $lockRes;


    $ceklogin=Member::where('emaile',$email)
    ->orwhere('hp',$email)
    ->first();

    // Member yang dinonaktifkan admin tidak boleh masuk (web & mobile).
    if ($ceklogin && (int)($ceklogin->aktif ?? 1) === 0) {
        return response()->json([
            'message' => 'Akun dinonaktifkan',
            'value' => '403',
        ], 403);
    }


    
    

    if(is_numeric($email)){
     
                      if($ceklogin){
                    
                  
          if(!hash_equals($buatpassword, (string)$ceklogin->passe) && !hash_equals($passwordLama, (string)$ceklogin->passe)){
                            return $this->loginLockGagal($kunciLogin);
                        }else{
                            $this->loginLockBersih($kunciLogin);
                            // Gerbang verifikasi email: dicek setelah password
                            // cocok agar tidak membocorkan status akun.
                            if ($ceklogin->confirmed !== 'yes') {
                                return response()->json([
                                    'value' => '201',
                                    'pesan' => 'Email belum diverifikasi. Silakan cek email Anda.',
                                    'email' => $ceklogin->emaile,
                                ]);
                            }
                             $ceklogin->id_token=$request->id_token;
                      $ceklogin->update();

                      return response()->json([
                      'value' => "200",
                      'email' => $ceklogin->emaile,
                      'name' => $ceklogin->name,
                      'id' => $ceklogin->id,
                      'admin' => $ceklogin->admin,
                      'hak' => $ceklogin->idrole ? (optional(Role::find($ceklogin->idrole))->izin ?: []) : [],
                      'mitra_id' => $ceklogin->mitra_id ? (int) $ceklogin->mitra_id : null,
                      'foto' => $ceklogin->foto ?: '',
                    ]);
                        }
                      /*
                      if(!$ceklogin || !Hash::check($password, $ceklogin->passe)){
                          return response()->json(
                          [
                            'message'=> 'User Name & Password Not Matchs',
                            'value'=>"205",
                              
                          ]
                          );
                          
                      } else {

                        $ceklogin->id_token=$request->id_token;
                        $ceklogin->update();
                        return response()->json([
                        'value' => "200",
                        'email' => $ceklogin->emaile,
                        'name' => $ceklogin->name,
                        'id' => $ceklogin->id,
                        'admin' => $ceklogin->admin,
                      ]);
                      }
                      
                      */

                  }else{
                    return response()->json(
                      [
                        'message'=> 'Email Member Not Found',
                        'value'=>"0" 
                      ]
                      );
                  }

    }else{
                  
                    
                    if($ceklogin){
                     
                           if(!hash_equals($buatpassword, (string)$ceklogin->passe) && !hash_equals($passwordLama, (string)$ceklogin->passe)){
                            return $this->loginLockGagal($kunciLogin);
                        }else{
                            $this->loginLockBersih($kunciLogin);
                            // Gerbang verifikasi email: dicek setelah password
                            // cocok agar tidak membocorkan status akun.
                            if ($ceklogin->confirmed !== 'yes') {
                                return response()->json([
                                    'value' => '201',
                                    'pesan' => 'Email belum diverifikasi. Silakan cek email Anda.',
                                    'email' => $ceklogin->emaile,
                                ]);
                            }
                              $ceklogin->id_token=$request->id_token;
                      $ceklogin->update();

                      return response()->json([
                      'value' => "200",
                      'email' => $ceklogin->emaile,
                      'name' => $ceklogin->name,
                      'id' => $ceklogin->id,
                      'admin' => $ceklogin->admin,
                      'hak' => $ceklogin->idrole ? (optional(Role::find($ceklogin->idrole))->izin ?: []) : [],
                      'mitra_id' => $ceklogin->mitra_id ? (int) $ceklogin->mitra_id : null,
                      'foto' => $ceklogin->foto ?: '',
                    ]);
                        }

                     
                     /*
                    if(!$ceklogin || !Hash::check($password, $ceklogin->passe)){
                        return response()->json(
                        [
                          'message'=> 'User Name & Password Not Matchs',
                          'value'=>"205",
                            
                        ]
                        );
                    } else {

                      $ceklogin->id_token=$request->id_token;
                      $ceklogin->update();

                      return response()->json([
                      'value' => "200",
                      'email' => $ceklogin->emaile,
                      'name' => $ceklogin->name,
                      'id' => $ceklogin->id,
                      'admin' => $ceklogin->admin,
                    ]);
                    }
                    */

                }else{
                  return response()->json(
                    [
                      'message'=> 'Email Member Not Found',
                      'value'=>"0" 
                    ]
                    );
                }


    }

    
    
  }


  public function updatepelanggan($id, Request $request){
    
    $data=Pelanggan::where('id',$id)->first();
    $data->nama=$request->nama;
    $data->alamat=$request->alamat;
    $data->update();
    return response()->json(
      [
        'message'=> 'Update Success',
        'code'=>200 
      ]
      );

  }
    

  public function editpelanggan($id){
    $data=Pelanggan::find($id);
    return response()->json($data);

  }

  public function deletepelanggan($id){
    $data=Pelanggan::find($id);
    if($data){
      $data->delete();
      return response()->json(
        [
          'message'=> 'Delete Success',
          'code'=>200 
        ]
        );
    }else{
      return response()->json(
        [
          'message'=> "Data dengan ID = $request->id Tidak Ditemukan",
          'code'=>404
        ]
        );
    }

  }

  public function savepelanggan(Request $request){

    $data=new Pelanggan();
    $data->nama=$request->nama;
    $data->alamat=$request->alamat;
    $data->save();
    return response()->json(
      [
         
          'message'=> 'Save Success',
          'code'=>200
      ]
      );
  }

    public function pelanggan(){
        $data = Pelanggan::All();
        return response()->json(
            [
                'pelangganku'=>$data,
                'message'=> 'Pelanggan',
                'code'=>200
            ]
            );
  
    }



 
    // ===== Fitur adopsi lindungihutan.com: statistik dampak, katalog
    // spesies + karbon, testimoni & partner (beranda web) =====

    // Angka dampak utk section statistik beranda web.
    public function statistikdampak(Request $request){
        $p = Pohon::selectRaw("COUNT(*) AS j, SUM(adopted='adopted') AS a, SUM(adopted='available') AS av, COUNT(DISTINCT desa) AS d")->first();
        return response()->json([
            'pohon' => (int)$p->j,
            'diadopsi' => (int)$p->a,
            'tersedia' => (int)$p->av,
            'desa' => (int)$p->d,
            'donatur' => (int)Member::count(),
            'donasi' => $this->totalDanaTerkumpul(),
        ]);
    }

    // 20 pengadopsi terkini (order terverifikasi) utk slider beranda.
    public function adopsiterkini(Request $request){
        $this->kedaluwarsaPembayaran();
        $rows = DB::table('data_adopsi as a')
            ->join('confirmation as c', 'c.invoice', '=', 'a.invoice')
            ->join('member as m', 'm.id', '=', 'a.pengasuh')
            ->leftJoin(DB::raw('(SELECT idpohon, MIN(id) AS pid FROM data_pohon GROUP BY idpohon) pmin'), 'pmin.idpohon', '=', 'a.idpohon')
            ->leftJoin('data_pohon as p', 'p.id', '=', 'pmin.pid')
            ->where('c.confirmation', 'yes')
            ->orderByDesc('a.tgl_adopt')
            ->orderByDesc('a.id')
            ->limit(20)
            ->get([
                'm.name as pengadopsi',
                'a.idpohon',
                'p.localname',
                'p.species',
                'a.desa',
                'a.tgl_adopt',
                'p.foto_pohon',
            ]);
        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'pengadopsi' => $r->pengadopsi,
                'idpohon' => $r->idpohon,
                'localname' => $r->localname,
                'species' => $r->species,
                'desa' => $r->desa,
                'tgl_adopt' => $r->tgl_adopt,
                // pass-through URL penuh dari DB (pola pohonhighlight)
                'foto' => $r->foto_pohon ?: null,
            ];
        }
        return response()->json($items);
    }

    // Daftar spesies katalog (A-Z) + jumlah pohon terdata per spesies.
    // species di data_pohon berantakan → dicocokkan via species_key
    // (variasi nama dipisah koma) terhadap TRIM(species) dalam SATU
    // query agregat.
    public function specieslist(Request $request){
        $rows = SpeciesCatalog::orderBy('nama_latin')->get();
        $perKey = Pohon::selectRaw("TRIM(species) AS s, COUNT(*) AS j")
            ->whereNotNull('species')->where('species', '!=', '')
            ->groupBy('s')->get()->keyBy('s');
        $perKeyAvail = Pohon::selectRaw("TRIM(species) AS s, COUNT(*) AS j")
            ->whereNotNull('species')->where('species', '!=', '')
            ->where('adopted', 'available')
            ->groupBy('s')->get()->keyBy('s');
        $items = [];
        foreach ($rows as $r) {
            $jml = 0;
            $tersedia = 0;
            foreach (array_map('trim', array_filter(explode(',', (string)$r->species_key))) as $key) {
                $jml += (int)($perKey[$key]->j ?? 0);
                $tersedia += (int)($perKeyAvail[$key]->j ?? 0);
            }
            $items[] = [
                'id' => $r->id,
                'nama_latin' => $r->nama_latin,
                'nama_lokal' => (string)$r->nama_lokal,
                'famili' => (string)$r->famili,
                'deskripsi' => (string)$r->deskripsi,
                'serapan_karbon' => $r->serapan_karbon !== null ? (float)$r->serapan_karbon : null,
                'foto' => $r->foto && str_starts_with($r->foto, 'http') ? $r->foto : ($r->foto ? $request->getSchemeAndHttpHost() . '/assets/' . $r->foto : ''),
                'jml_pohon' => $jml,
                'jml_tersedia' => $tersedia,
            ];
        }
        return response()->json($items);
    }

    // Detail spesies + pohon available & breakdown desa terkait.
    public function speciesdetail(Request $request, $id){
        $r = SpeciesCatalog::find($id);
        if (!$r) {
            return response()->json(null, 404);
        }
        $keys = array_values(array_map('trim', array_filter(explode(',', (string)$r->species_key))));
        $base = function () use ($keys) {
            $q = Pohon::query();
            if ($keys) {
                $q->whereRaw("TRIM(species) IN (" . implode(',', array_fill(0, count($keys), '?')) . ")", $keys);
            } else {
                $q->whereRaw('0 = 1'); // tanpa key → tak ada pohon terkait
            }
            return $q;
        };
        $totalTerkait = $base()->count();
        $tersediaTerkait = $base()->where('adopted', 'available')->count();
        // Kartu memperlihatkan status asli pohon (tersedia/dipesan/diadopsi):
        // hingga 12 pohon tersedia + hingga 4 non-tersedia agar status lain
        // tetap terwakili walau spesiesnya populer.
        $pohonTerkait = $base()->where('adopted', 'available')->orderBy('idpohon')->limit(12)->get()
            ->concat(
                $base()->where('adopted', '<>', 'available')
                    ->orderByRaw("CASE adopted WHEN 'reserved' THEN 0 ELSE 1 END")
                    ->orderBy('idpohon')
                    ->limit(4)
                    ->get(),
            );
        $desaRows = $base()->selectRaw("desa, COUNT(*) AS j")->groupBy('desa')->get();

        $pohon = [];
        foreach ($pohonTerkait as $p) {
            $pohon[] = [
                'idpohon' => $p->idpohon,
                'localname' => $p->localname,
                'species' => $p->species,
                'desa' => $p->desa,
                'harga' => $p->harga,
                'foto_pohon' => $p->foto_pohon,
                'adopted' => $p->adopted,
            ];
        }
        $desa = [];
        foreach ($desaRows as $d) {
            $desa[] = ['nama' => $d->desa, 'jml' => (int)$d->j];
        }

        return response()->json([
            'id' => $r->id,
            'nama_latin' => $r->nama_latin,
            'nama_lokal' => (string)$r->nama_lokal,
            'famili' => (string)$r->famili,
            'deskripsi' => (string)$r->deskripsi,
            'serapan_karbon' => $r->serapan_karbon !== null ? (float)$r->serapan_karbon : null,
            'foto' => $r->foto && str_starts_with($r->foto, 'http') ? $r->foto : ($r->foto ? $request->getSchemeAndHttpHost() . '/assets/' . $r->foto : ''),
            'species_key' => (string)$r->species_key,
            'jml_pohon' => $totalTerkait,
            'jml_tersedia' => $tersediaTerkait,
            'pohon' => $pohon,
            'desa' => $desa,
        ]);
    }

    // ===== CRUD spesies (admin web) =====

    public function tambahspecies(Request $request){
        $namaLatin = trim((string)$request->input('nama_latin'));
        if ($namaLatin === '') {
            return response()->json(['value' => '400', 'pesan' => 'Nama latin wajib diisi'], 400);
        }
        if (SpeciesCatalog::where('nama_latin', $namaLatin)->exists()) {
            return response()->json(['value' => '400', 'pesan' => 'Nama latin sudah ada di katalog'], 400);
        }
        $s = new SpeciesCatalog();
        $s->nama_latin = $namaLatin;
        $s->nama_lokal = trim((string)$request->input('nama_lokal')) ?: null;
        $s->famili = trim((string)$request->input('famili')) ?: null;
        $s->deskripsi = trim((string)$request->input('deskripsi')) ?: null;
        $karbon = str_replace(',', '.', trim((string)$request->input('serapan_karbon')));
        $s->serapan_karbon = $karbon !== '' ? (is_numeric($karbon) ? $karbon : null) : null;
        $s->foto = trim((string)$request->input('foto')) ?: null;
        $s->species_key = trim((string)$request->input('species_key')) ?: null;
        $s->save();
        return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $s->id]);
    }

    public function editspecies(Request $request){
        $s = SpeciesCatalog::find($request->id);
        if (!$s) {
            return response()->json(['value' => '404', 'pesan' => 'Spesies tidak ditemukan'], 404);
        }
        if ($request->filled('nama_latin')) {
            $namaLatin = trim((string)$request->input('nama_latin'));
            if ($namaLatin === '') {
                return response()->json(['value' => '400', 'pesan' => 'Nama latin wajib diisi'], 400);
            }
            $s->nama_latin = $namaLatin;
        }
        if ($request->filled('nama_lokal')) $s->nama_lokal = trim((string)$request->input('nama_lokal'));
        if ($request->filled('famili')) $s->famili = trim((string)$request->input('famili'));
        if ($request->filled('deskripsi')) $s->deskripsi = trim((string)$request->input('deskripsi'));
        if ($request->filled('serapan_karbon')) {
            $karbon = str_replace(',', '.', trim((string)$request->input('serapan_karbon')));
            $s->serapan_karbon = is_numeric($karbon) ? $karbon : null;
        }
        if ($request->filled('foto')) $s->foto = trim((string)$request->input('foto'));
        if ($request->filled('species_key')) $s->species_key = trim((string)$request->input('species_key'));
        $s->save();
        return response()->json(['value' => '200', 'pesan' => 'Success']);
    }

    public function hapusspecies(Request $request){
        $s = SpeciesCatalog::find($request->id);
        if (!$s) {
            return response()->json(['value' => '404', 'pesan' => 'Spesies tidak ditemukan'], 404);
        }
        $s->delete();
        return response()->json(['value' => '200', 'pesan' => 'Success']);
    }

    // ===== Testimoni & partner beranda (admin web) =====

    public function testimonilist(){
        return response()->json(Testimoni::orderBy('urutan')->orderByDesc('id')->get());
    }

    public function tambahtestimoni(Request $request){
        $nama = trim((string)$request->input('nama'));
        $isi = trim((string)$request->input('isi'));
        if ($nama === '' || $isi === '') {
            return response()->json(['value' => '400', 'pesan' => 'Nama dan isi testimoni wajib diisi'], 400);
        }
        $t = new Testimoni();
        $t->nama = $nama;
        $t->peran = trim((string)$request->input('peran')) ?: null;
        $t->isi = $isi;
        $t->urutan = (int)($request->input('urutan') ?? 0);
        $t->save();
        return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $t->id]);
    }

    public function edittestimoni(Request $request){
        $t = Testimoni::find($request->id);
        if (!$t) {
            return response()->json(['value' => '404', 'pesan' => 'Testimoni tidak ditemukan'], 404);
        }
        if ($request->filled('nama')) $t->nama = trim((string)$request->input('nama'));
        if ($request->filled('peran')) $t->peran = trim((string)$request->input('peran'));
        if ($request->filled('isi')) $t->isi = trim((string)$request->input('isi'));
        if ($request->filled('urutan')) $t->urutan = (int)$request->input('urutan');
        $t->save();
        return response()->json(['value' => '200', 'pesan' => 'Success']);
    }

    public function hapustestimoni(Request $request){
        $t = Testimoni::find($request->id);
        if (!$t) {
            return response()->json(['value' => '404', 'pesan' => 'Testimoni tidak ditemukan'], 404);
        }
        $t->delete();
        return response()->json(['value' => '200', 'pesan' => 'Success']);
    }

    public function partnerlist(Request $request){
        $items = [];
        foreach (Partner::orderBy('urutan')->orderByDesc('id')->get() as $k) {
            $items[] = [
                'id' => $k->id,
                'nama' => $k->nama,
                'logo' => $k->logo ? $request->getSchemeAndHttpHost() . '/assets/' . $k->logo : '',
                'url' => (string)$k->url,
                'urutan' => (int)$k->urutan,
            ];
        }
        return response()->json($items);
    }

    public function tambahpartner(Request $request){
        $nama = trim((string)$request->input('nama'));
        if ($nama === '') {
            return response()->json(['value' => '400', 'pesan' => 'Nama partner wajib diisi'], 400);
        }
        $p = new Partner();
        $p->nama = $nama;
        $p->logo = trim((string)$request->input('logo')) ?: null;
        $p->url = trim((string)$request->input('url')) ?: null;
        $p->urutan = (int)($request->input('urutan') ?? 0);
        $p->save();
        return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $p->id]);
    }

    public function editpartner(Request $request){
        $p = Partner::find($request->id);
        if (!$p) {
            return response()->json(['value' => '404', 'pesan' => 'Partner tidak ditemukan'], 404);
        }
        if ($request->filled('nama')) $p->nama = trim((string)$request->input('nama'));
        if ($request->filled('logo')) $p->logo = trim((string)$request->input('logo'));
        if ($request->filled('url')) $p->url = trim((string)$request->input('url'));
        if ($request->filled('urutan')) $p->urutan = (int)$request->input('urutan');
        $p->save();
        return response()->json(['value' => '200', 'pesan' => 'Success']);
    }

    public function hapuspartner(Request $request){
        $p = Partner::find($request->id);
        if (!$p) {
            return response()->json(['value' => '404', 'pesan' => 'Partner tidak ditemukan'], 404);
        }
        $p->delete();
        return response()->json(['value' => '200', 'pesan' => 'Success']);
    }

    // ===== Cerita dampak (Impact Stories) untuk halaman publik web =====

    public function ceritalist(Request $request){
        $data = Cerita::orderByDesc('created_at')->get();
        $items = array();
        foreach ($data as $k) {
            $b['id'] = $k->id;
            $b['judul'] = $k->judul;
            $b['narasumber'] = $k->narasumber;
            $b['peran'] = $k->peran ?: '';
            $b['lokasi'] = $k->lokasi ?: '';
            $b['isi'] = $k->isi;
            $b['foto'] = $k->foto ? $request->getSchemeAndHttpHost() . '/assets/' . $k->foto : '';
            $b['created_at'] = $k->created_at->format('Y-m-d H:i:s');
            array_push($items, $b);
        }
        return response()->json($items);
    }

    public function tambahcerita(Request $request){
        $judul = trim((string)$request->input('judul'));
        $isi = trim((string)$request->input('isi'));
        $narasumber = trim((string)$request->input('narasumber'));
        if ($judul === '' || $isi === '' || $narasumber === '') {
            return response()->json(['value' => '400', 'pesan' => 'Judul, narasumber, dan isi cerita wajib diisi'], 400);
        }
        $c = new Cerita();
        $c->judul = $judul;
        $c->narasumber = $narasumber;
        $c->peran = trim((string)$request->input('peran')) ?: null;
        $c->lokasi = trim((string)$request->input('lokasi')) ?: null;
        $c->isi = $isi;
        $c->foto = trim((string)$request->input('foto')) ?: null;
        $c->save();
        return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $c->id]);
    }

    public function editcerita(Request $request){
        $c = Cerita::find($request->id);
        if (!$c) {
            return response()->json(['value' => '404', 'pesan' => 'Cerita tidak ditemukan'], 404);
        }
        if ($request->filled('judul')) $c->judul = trim((string)$request->input('judul'));
        if ($request->filled('narasumber')) $c->narasumber = trim((string)$request->input('narasumber'));
        if ($request->filled('peran')) $c->peran = trim((string)$request->input('peran'));
        if ($request->filled('lokasi')) $c->lokasi = trim((string)$request->input('lokasi'));
        if ($request->filled('isi')) $c->isi = trim((string)$request->input('isi'));
        if ($request->filled('foto')) $c->foto = trim((string)$request->input('foto'));
        $c->save();
        return response()->json(['value' => '200', 'pesan' => 'Success']);
    }

    public function hapuscerita(Request $request){
        $c = Cerita::find($request->id);
        if (!$c) {
            return response()->json(['value' => '404', 'pesan' => 'Cerita tidak ditemukan'], 404);
        }
        $c->delete();
        return response()->json(['value' => '200', 'pesan' => 'Success']);
    }

    // ===== Laporan kegiatan petugas tagging (admin panel web) =====
    // Petugas membuat laporan kegiatan lapangan (tagging/pemantauan/papan/
    // lainnya) beserta galeri foto bukti. Web membatasi: petugas hanya
    // laporan miliknya (param idpetugas), admin melihat semua.

    private function laporanKeJson($request, $k){
        $petugas = Member::find($k->idpetugas);
        $b['id'] = $k->id;
        $b['idpetugas'] = $k->idpetugas;
        $b['petugas'] = $petugas ? $petugas->name : '';
        $b['judul'] = $k->judul;
        $b['slug'] = $k->slug;
        $b['jenis'] = $k->jenis;
        $b['desa'] = $k->desa ?: '';
        $b['tanggal'] = $k->tanggal instanceof \Carbon\Carbon ? $k->tanggal->format('Y-m-d') : (string)$k->tanggal;
        $b['tanggal_selesai'] = $k->tanggal_selesai instanceof \Carbon\Carbon ? $k->tanggal_selesai->format('Y-m-d') : (string)($k->tanggal_selesai ?? '');
        $b['isi'] = $k->isi;
        $b['dana'] = $k->dana !== null ? (float)$k->dana : null;
        $b['hasil'] = (string)($k->hasil ?? '');
        $b['status'] = $k->status ?: 'terkirim';
        $b['created_at'] = $k->created_at ? $k->created_at->format('Y-m-d H:i:s') : '';
        $b['foto'] = LaporanFoto::where('idlaporan', $k->id)
            ->orderBy('id')
            ->get()
            ->map(function ($f) { return ['id' => $f->id, 'url' => $f->url]; })
            ->values()
            ->all();
        return $b;
    }

    public function laporanlist(Request $request){
        $q = LaporanKegiatan::query();
        if ($request->filled('id')) {
            $q->where('id', $request->id);
        }
        if ($request->filled('slug')) {
            $q->where('slug', $request->slug);
        }
        if ($request->filled('idpetugas')) {
            $q->where('idpetugas', $request->idpetugas);
        }
        if ($request->filled('status')) {
            $q->where('status', $request->status);
        }
        $data = $q->orderByDesc('tanggal')->orderByDesc('id')->get();
        return response()->json($data->map(fn ($k) => $this->laporanKeJson($request, $k))->values());
    }

    public function tambahlaporan(Request $request){
        $judul = trim((string)$request->input('judul'));
        $isi = trim((string)$request->input('isi'));
        $tanggal = trim((string)$request->input('tanggal'));
        $idpetugas = (int)$request->input('idpetugas');
        $status = trim((string)$request->input('status')) ?: 'terkirim';
        if (!in_array($status, ['draft', 'terkirim', 'disetujui'])) {
            return response()->json(['value' => '400', 'pesan' => 'Status laporan tidak valid'], 400);
        }
        if ($status !== 'draft' && ($judul === '' || $isi === '' || $tanggal === '' || !$idpetugas)) {
            return response()->json(['value' => '400', 'pesan' => 'Judul, tanggal, uraian, dan petugas wajib diisi untuk laporan yang dikirim'], 400);
        }
        if (!$idpetugas) {
            return response()->json(['value' => '400', 'pesan' => 'Petugas wajib diisi'], 400);
        }
        if (!Member::where('id', $idpetugas)->exists()) {
            return response()->json(['value' => '404', 'pesan' => 'Petugas tidak ditemukan'], 404);
        }
        $jenis = trim((string)$request->input('jenis')) ?: 'lainnya';
        if (!in_array($jenis, ['tagging', 'pemantauan', 'papan', 'lainnya'])) {
            return response()->json(['value' => '400', 'pesan' => 'Jenis kegiatan tidak valid'], 400);
        }
        $dana = $request->filled('dana') && $request->dana !== '' ? (float)str_replace(',', '.', preg_replace('/[^0-9,.]/', '', (string)$request->dana)) : null;
        if ($dana !== null && $dana < 0) {
            return response()->json(['value' => '400', 'pesan' => 'Dana yang digunakan tidak valid'], 400);
        }
        $tanggalSelesai = trim((string)$request->input('tanggal_selesai')) ?: null;
        $l = new LaporanKegiatan();
        $l->idpetugas = $idpetugas;
        $l->judul = $judul !== '' ? $judul : 'Draft Laporan';
        $l->jenis = $jenis;
        $l->desa = trim((string)$request->input('desa')) ?: null;
        $l->tanggal = $tanggal !== '' ? $tanggal : now()->toDateString();
        $l->tanggal_selesai = $tanggalSelesai;
        $l->isi = $isi;
        $l->dana = $dana;
        $l->hasil = trim((string)$request->input('hasil'));
        $l->status = $status;
        $l->save();
        return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $l->id, 'status' => $status]);
    }

    public function editlaporan(Request $request){
        $l = LaporanKegiatan::find($request->id);
        if (!$l) {
            return response()->json(['value' => '404', 'pesan' => 'Laporan tidak ditemukan'], 404);
        }
        if ($request->filled('judul')) $l->judul = trim((string)$request->input('judul'));
        if ($request->filled('isi')) $l->isi = trim((string)$request->input('isi'));
        if ($request->filled('tanggal')) $l->tanggal = trim((string)$request->input('tanggal'));
        if ($request->has('tanggal_selesai')) $l->tanggal_selesai = trim((string)$request->input('tanggal_selesai')) ?: null;
        if ($request->has('dana')) {
            $dana = $request->filled('dana') && $request->dana !== '' ? (float)str_replace(',', '.', preg_replace('/[^0-9,.]/', '', (string)$request->dana)) : null;
            if ($dana !== null && $dana < 0) {
                return response()->json(['value' => '400', 'pesan' => 'Dana yang digunakan tidak valid'], 400);
            }
            $l->dana = $dana;
        }
        if ($request->has('hasil')) $l->hasil = trim((string)$request->input('hasil'));
        if ($request->filled('status')) {
            $status = trim((string)$request->input('status'));
            if (!in_array($status, ['draft', 'terkirim', 'disetujui'])) {
                return response()->json(['value' => '400', 'pesan' => 'Status laporan tidak valid'], 400);
            }
            if ($status !== 'draft') {
                $judul = $request->filled('judul') ? trim((string)$request->input('judul')) : $l->judul;
                $isi = $request->filled('isi') ? trim((string)$request->input('isi')) : $l->isi;
                $tanggal = $request->filled('tanggal') ? trim((string)$request->input('tanggal')) : (string)$l->tanggal;
                if ($judul === '' || $isi === '' || $tanggal === '') {
                    return response()->json(['value' => '400', 'pesan' => 'Nama kegiatan, tanggal, dan uraian wajib diisi sebelum dikirim'], 400);
                }
            }
            $l->status = $status;
        }
        if ($request->filled('jenis')) {
            $jenis = trim((string)$request->input('jenis'));
            if (!in_array($jenis, ['tagging', 'pemantauan', 'papan', 'lainnya'])) {
                return response()->json(['value' => '400', 'pesan' => 'Jenis kegiatan tidak valid'], 400);
            }
            $l->jenis = $jenis;
        }
        if ($request->has('desa')) $l->desa = trim((string)$request->input('desa')) ?: null;
        $l->save();
        return response()->json(['value' => '200', 'pesan' => 'Success', 'status' => $l->status]);
    }

    // Setujui laporan terkirim (admin) — validasi kelengkapan lalu set status.
    public function approvelaporan(Request $request){
        $l = LaporanKegiatan::find($request->id);
        if (!$l) {
            return response()->json(['value' => '404', 'pesan' => 'Laporan tidak ditemukan'], 404);
        }
        $tanggal = $l->tanggal instanceof \Carbon\Carbon ? $l->tanggal->toDateString() : (string)$l->tanggal;
        if (trim((string)$l->judul) === '' || trim((string)$l->isi) === '' || $tanggal === '') {
            return response()->json(['value' => '400', 'pesan' => 'Laporan belum lengkap — nama kegiatan, tanggal, dan uraian wajib diisi'], 400);
        }
        $l->status = 'disetujui';
        $l->save();
        return response()->json(['value' => '200', 'pesan' => 'Success', 'status' => $l->status]);
    }

    // Hapus file fisik foto laporan di public/upload/laporan (hanya milik
    // folder kita — URL lama dari domain lain dibiarkan).
    private function hapusFileLaporanFoto($url){
        $m = preg_match('#/upload/laporan/([A-Za-z0-9._-]+)$#', (string)$url, $mm);
        if (!$m) return;
        $path = base_path('public/upload/laporan/'.$mm[1]);
        if (is_file($path)) @unlink($path);
    }

    public function hapuslaporan(Request $request){
        $l = LaporanKegiatan::find($request->id);
        if (!$l) {
            return response()->json(['value' => '404', 'pesan' => 'Laporan tidak ditemukan'], 404);
        }
        foreach (LaporanFoto::where('idlaporan', $l->id)->get() as $f) {
            $this->hapusFileLaporanFoto($f->url);
            $f->delete();
        }
        $l->delete();
        return response()->json(['value' => '200', 'pesan' => 'Success']);
    }

    public function uploadlaporanfoto(Request $request){
        $l = LaporanKegiatan::find($request->idlaporan);
        if (!$l) {
            return response()->json(['value' => '404', 'pesan' => 'Laporan tidak ditemukan'], 404);
        }
        [$url, $err] = $this->prosesUploadFoto($request, 'laporan', 'idlaporan');
        if ($err) return $err;
        if ($url === null) {
            return response()->json(['value' => '400', 'pesan' => 'File foto wajib diisi'], 400);
        }
        $f = new LaporanFoto();
        $f->idlaporan = $l->id;
        $f->url = $url;
        $f->save();
        return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $f->id, 'url' => $url]);
    }

    public function hapuslaporanfoto(Request $request){
        $f = LaporanFoto::find($request->id);
        if (!$f) {
            return response()->json(['value' => '404', 'pesan' => 'Foto tidak ditemukan'], 404);
        }
        $this->hapusFileLaporanFoto($f->url);
        $f->delete();
        return response()->json(['value' => '200', 'pesan' => 'Success']);
    }

    // ===================== Laporan BTOR (per desa × per petugas) =====================
    // Laporan kegiatan tagging yang digenerate dari order tagging selesai
    // (data_adopsi.proses=3). Satu order hanya boleh masuk satu BTOR
    // (btor_order.idadopsi UNIQUE). Alur: draft → terkirim → disetujui
    // (verifikasi admin) → memo pencairan dana.

    private function btorKeJson($k){
        $petugas = Member::find($k->idpetugas);
        $b = [];
        $b['id'] = $k->id;
        $b['idpetugas'] = $k->idpetugas;
        $b['petugas'] = $petugas ? $petugas->name : '';
        $b['iddesa'] = $k->iddesa;
        $b['desa'] = (string)($k->desa_nama ?? '');
        $b['judul'] = $k->judul;
        $b['tanggal'] = $k->tanggal instanceof \Carbon\Carbon ? $k->tanggal->format('Y-m-d') : (string)$k->tanggal;
        $b['tanggal_selesai'] = $k->tanggal_selesai instanceof \Carbon\Carbon ? $k->tanggal_selesai->format('Y-m-d') : (string)($k->tanggal_selesai ?? '');
        $b['isi'] = (string)($k->isi ?? '');
        $b['dana'] = $k->dana !== null ? (float)$k->dana : null;
        $b['hasil'] = (string)($k->hasil ?? '');
        $b['status'] = $k->status ?: 'terkirim';
        $b['catatan_revisi'] = (string)($k->catatan_revisi ?? '');
        $b['jabatan'] = (string)($k->jabatan ?? '');
        $b['tim_tagging'] = (string)($k->tim_tagging ?? '');
        $b['rekening_at'] = (string)($k->rekening_at ?? '');
        $b['rekening_bank'] = (string)($k->rekening_bank ?? '');
        $b['rekening_norek'] = (string)($k->rekening_norek ?? '');
        $b['created_at'] = $k->created_at ? $k->created_at->format('Y-m-d H:i:s') : '';
        $b['jml_order'] = (int) BtorOrder::where('idbtor', $k->id)->count();
        $b['total_price'] = (float) DB::table('btor_order as bo')
            ->join('data_adopsi as a', 'a.id', '=', 'bo.idadopsi')
            ->where('bo.idbtor', $k->id)
            ->sum('a.price');
        $b['memo'] = $this->btorMemoJson(BtorMemo::where('idbtor', $k->id)->first());
        return $b;
    }

    private function btorMemoJson($m){
        if (!$m) return null;
        return [
            'id' => $m->id,
            'nomor' => $m->nomor,
            'tanggal' => $m->tanggal instanceof \Carbon\Carbon ? $m->tanggal->format('Y-m-d') : (string)$m->tanggal,
            'dari' => (string)($m->dari ?? ''),
            'kepada' => (string)($m->kepada ?? ''),
            'proyek' => (string)($m->proyek ?? ''),
            'isi' => (string)($m->isi ?? ''),
            'jumlah' => (float)$m->jumlah,
            'penerima' => $m->penerima,
            'bank' => (string)($m->bank ?? ''),
            'norek' => (string)($m->norek ?? ''),
            'keperluan' => (string)($m->keperluan ?? ''),
            'ttd_nama' => (string)($m->ttd_nama ?? ''),
            'ttd_jabatan' => (string)($m->ttd_jabatan ?? ''),
            'status_pencairan' => $m->status_pencairan ?: 'menunggu',
            'catatan_pencairan' => (string)($m->catatan_pencairan ?? ''),
            'bukti_pencairan' => (string)($m->bukti_pencairan ?? ''),
            'created_at' => $m->created_at ? $m->created_at->format('Y-m-d H:i:s') : '',
        ];
    }

    private function catatRiwayatBtor($idbtor, $aksi, $catatan = null, $oleh = null){
        $r = new BtorRiwayat();
        $r->idbtor = $idbtor;
        $r->aksi = $aksi;
        $r->catatan = $catatan;
        $r->oleh = $oleh;
        $r->save();
    }

    public function btorlist(Request $request){
        $q = Btor::query();
        if ($request->filled('id')) {
            $q->where('id', $request->id);
        }
        if ($request->filled('idpetugas')) {
            $q->where('idpetugas', $request->idpetugas);
        }
        if ($request->filled('iddesa')) {
            $q->where('iddesa', $request->iddesa);
        }
        if ($request->filled('status')) {
            $q->where('status', $request->status);
        }
        return response()->json($q->orderByDesc('id')->get()->map(fn ($k) => $this->btorKeJson($k))->values()->all());
    }

    public function btordetail(Request $request){
        $b = Btor::find($request->id);
        if (!$b) {
            return response()->json(['value' => '404', 'pesan' => 'BTOR tidak ditemukan'], 404);
        }
        $out = $this->btorKeJson($b);

        // idpohon tak unik di data_pohon → dedup MIN(id) agar join 1:1 (anti fan-out)
        $out['orders'] = DB::table('btor_order as bo')
            ->join('data_adopsi as a', 'a.id', '=', 'bo.idadopsi')
            ->leftJoin(DB::raw('(SELECT idpohon, MIN(id) AS pmin_id FROM data_pohon GROUP BY idpohon) pmin'), 'pmin.idpohon', '=', 'a.idpohon')
            ->leftJoin('data_pohon as p', 'p.id', '=', 'pmin.pmin_id')
            ->where('bo.idbtor', $b->id)
            ->orderBy('a.idpohon')
            ->get([
                'a.id as idadopsi',
                'a.idpohon',
                'a.invoice',
                'a.nama',
                'a.price',
                'a.proses',
                'p.localname',
                DB::raw('(SELECT COUNT(*) FROM foto_tagging f WHERE f.idadopsi = a.id) as jml_foto'),
                DB::raw('(SELECT MAX(f2.tanggal) FROM foto_tagging f2 WHERE f2.idadopsi = a.id) as tgl_tagging'),
            ])
            ->map(function ($r) {
                return [
                    'idadopsi' => $r->idadopsi,
                    'idpohon' => $r->idpohon,
                    'invoice' => $r->invoice,
                    'donatur' => $r->nama,
                    'price' => (float)$r->price,
                    'proses' => (int)$r->proses,
                    'localname' => $r->localname ?: $r->idpohon,
                    'jml_foto' => (int)$r->jml_foto,
                    'tgl_tagging' => $r->tgl_tagging,
                    'foto' => Fototaging::where('idadopsi', $r->idadopsi)
                        ->orderByDesc('id')
                        ->limit(3)
                        ->get(['id', 'urlGambar'])
                        ->map(fn ($f) => ['id' => $f->id, 'url' => $f->urlGambar])
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();

        $out['riwayat'] = BtorRiwayat::where('idbtor', $b->id)
            ->orderBy('id')
            ->get()
            ->map(function ($r) {
                $m = $r->oleh ? Member::find($r->oleh) : null;
                return [
                    'aksi' => $r->aksi,
                    'catatan' => (string)($r->catatan ?? ''),
                    'oleh' => $m ? $m->name : '',
                    'waktu' => $r->created_at ? $r->created_at->format('Y-m-d H:i:s') : '',
                ];
            })
            ->values()
            ->all();

        return response()->json($out);
    }

    // Order tagging SELESAI di satu desa yang belum pernah dilaporkan —
    // kandidat isi BTOR untuk pasangan (petugas, desa). punya_foto menandai
    // order yang fotonya diunggah petugas itu sendiri.
    public function btororderkandidat(Request $request){
        $idpetugas = (int)$request->input('idpetugas');
        $iddesa = (int)$request->input('iddesa');
        // Saat edit BTOR, order milik BTOR itu sendiri tetap tampil di
        // checklist (yang dikecualikan hanya order BTOR lain).
        $idbtor = (int)$request->input('idbtor') ?: 0;
        $desa = Desa::find($iddesa);
        if (!$desa) {
            return response()->json(['value' => '404', 'pesan' => 'Desa tidak ditemukan'], 404);
        }
        if (!Member::find($idpetugas)) {
            return response()->json(['value' => '404', 'pesan' => 'Petugas tidak ditemukan'], 404);
        }
        $rows = DB::table('data_adopsi as a')
            ->leftJoin(DB::raw('(SELECT idpohon, MIN(id) AS pmin_id FROM data_pohon GROUP BY idpohon) pmin'), 'pmin.idpohon', '=', 'a.idpohon')
            ->leftJoin('data_pohon as p', 'p.id', '=', 'pmin.pmin_id')
            ->where('a.desa', $desa->nama)
            ->where('a.proses', 3)
            ->whereNotIn('a.id', function ($q) use ($idbtor) {
                $q->select('idadopsi')->from('btor_order');
                if ($idbtor) $q->where('idbtor', '!=', $idbtor);
            })
            ->orderByDesc('a.id')
            ->limit(500)
            ->get([
                'a.id as idadopsi',
                'a.idpohon',
                'a.invoice',
                'a.nama',
                'a.price',
                'p.localname',
                DB::raw('(SELECT COUNT(*) FROM foto_tagging f WHERE f.idadopsi = a.id) as jml_foto'),
                DB::raw('(SELECT COUNT(*) FROM foto_tagging f2 WHERE f2.idadopsi = a.id AND f2.idmember = ' . $idpetugas . ') > 0 as punya_foto'),
            ]);
        return response()->json(collect($rows)->map(function ($r) {
            return [
                'idadopsi' => $r->idadopsi,
                'idpohon' => $r->idpohon,
                'invoice' => $r->invoice,
                'donatur' => $r->nama,
                'price' => (float)$r->price,
                'localname' => $r->localname ?: $r->idpohon,
                'jml_foto' => (int)$r->jml_foto,
                'punya_foto' => (int)$r->punya_foto === 1,
            ];
        })->sortByDesc('punya_foto')->values()->all());
    }

    private function parseRupiah($raw){
        return (float)str_replace(',', '.', preg_replace('/[^0-9,.]/', '', (string)$raw));
    }

    public function tambahbtor(Request $request){
        $idpetugas = (int)$request->input('idpetugas');
        $iddesa = (int)$request->input('iddesa');
        $petugas = Member::find($idpetugas);
        if (!$petugas) {
            return response()->json(['value' => '404', 'pesan' => 'Petugas tidak ditemukan'], 404);
        }
        $desa = Desa::find($iddesa);
        if (!$desa) {
            return response()->json(['value' => '404', 'pesan' => 'Desa tidak ditemukan'], 404);
        }
        $judul = trim((string)$request->input('judul'));
        $isi = trim((string)$request->input('isi'));
        $tanggal = trim((string)$request->input('tanggal')) ?: now()->toDateString();
        $status = in_array($request->input('status'), ['draft', 'terkirim']) ? $request->input('status') : 'terkirim';
        $ids = collect((array)$request->input('idorder'))
            ->map(fn ($v) => (int)$v)
            ->filter()
            ->unique()
            ->values();
        if ($status === 'terkirim') {
            if ($judul === '' || $isi === '' || $ids->isEmpty()) {
                return response()->json(['value' => '400', 'pesan' => 'Judul, catatan kegiatan, dan minimal satu order wajib diisi sebelum dikirim'], 400);
            }
        }
        if ($ids->isNotEmpty()) {
            $ada = DB::table('data_adopsi')->where('proses', 3)->whereIn('id', $ids)->pluck('id');
            if ($ada->count() !== $ids->count()) {
                return response()->json(['value' => '400', 'pesan' => 'Ada order yang tidak valid atau belum selesai ditagging'], 400);
            }
            $dipakai = DB::table('btor_order')->whereIn('idadopsi', $ids)->pluck('idadopsi');
            if ($dipakai->isNotEmpty()) {
                return response()->json(['value' => '400', 'pesan' => 'Ada order yang sudah masuk BTOR lain'], 400);
            }
        }

        $b = new Btor();
        $b->idpetugas = $idpetugas;
        $b->iddesa = $iddesa;
        $b->desa_nama = $desa->nama;
        $b->judul = $judul !== '' ? $judul : ('BTOR Tagging ' . $desa->nama);
        $b->tanggal = $tanggal;
        $b->tanggal_selesai = trim((string)$request->input('tanggal_selesai')) ?: null;
        $b->isi = $isi !== '' ? $isi : null;
        $b->dana = $request->filled('dana') && $request->dana !== '' ? $this->parseRupiah($request->dana) : null;
        $b->hasil = trim((string)$request->input('hasil')) ?: null;
        $b->jabatan = trim((string)$request->input('jabatan')) ?: null;
        $b->tim_tagging = trim((string)$request->input('tim_tagging')) ?: null;
        $b->rekening_at = trim((string)$request->input('rekening_at')) ?: null;
        $b->rekening_bank = trim((string)$request->input('rekening_bank')) ?: null;
        $b->rekening_norek = trim((string)$request->input('rekening_norek')) ?: null;
        $b->status = $status;
        $b->created_by = (int)$request->input('oleh') ?: null;
        $b->save();
        foreach ($ids as $idadopsi) {
            $o = new BtorOrder();
            $o->idbtor = $b->id;
            $o->idadopsi = $idadopsi;
            $o->save();
        }
        if ($status === 'terkirim') {
            $this->catatRiwayatBtor($b->id, 'dikirim', null, $b->idpetugas);
        }
        return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $b->id, 'status' => $status]);
    }

    public function editbtor(Request $request){
        $b = Btor::find($request->id);
        if (!$b) {
            return response()->json(['value' => '404', 'pesan' => 'BTOR tidak ditemukan'], 404);
        }
        $ubahIsi = $request->hasAny(['judul', 'tanggal', 'tanggal_selesai', 'isi', 'dana', 'hasil', 'jabatan', 'tim_tagging', 'rekening_at', 'rekening_bank', 'rekening_norek', 'idorder']);
        if ($ubahIsi && !in_array($b->status, ['draft', 'revisi'])) {
            return response()->json(['value' => '400', 'pesan' => 'BTOR yang sudah terkirim/disetujui tidak bisa diubah isinya'], 400);
        }
        if ($request->has('judul')) $b->judul = trim((string)$request->input('judul')) ?: $b->judul;
        if ($request->has('tanggal')) $b->tanggal = trim((string)$request->input('tanggal')) ?: $b->tanggal;
        if ($request->has('tanggal_selesai')) $b->tanggal_selesai = trim((string)$request->input('tanggal_selesai')) ?: null;
        if ($request->has('isi')) $b->isi = trim((string)$request->input('isi')) ?: null;
        if ($request->has('dana')) {
            $b->dana = $request->filled('dana') && $request->dana !== '' ? $this->parseRupiah($request->dana) : null;
        }
        if ($request->has('hasil')) $b->hasil = trim((string)$request->input('hasil')) ?: null;
        if ($request->has('jabatan')) $b->jabatan = trim((string)$request->input('jabatan')) ?: null;
        if ($request->has('tim_tagging')) $b->tim_tagging = trim((string)$request->input('tim_tagging')) ?: null;
        if ($request->has('rekening_at')) $b->rekening_at = trim((string)$request->input('rekening_at')) ?: null;
        if ($request->has('rekening_bank')) $b->rekening_bank = trim((string)$request->input('rekening_bank')) ?: null;
        if ($request->has('rekening_norek')) $b->rekening_norek = trim((string)$request->input('rekening_norek')) ?: null;
        if ($request->has('idorder')) {
            $ids = collect((array)$request->input('idorder'))
                ->map(fn ($v) => (int)$v)
                ->filter()
                ->unique()
                ->values();
            if ($ids->isNotEmpty()) {
                $ada = DB::table('data_adopsi')->where('proses', 3)->whereIn('id', $ids)->pluck('id');
                if ($ada->count() !== $ids->count()) {
                    return response()->json(['value' => '400', 'pesan' => 'Ada order yang tidak valid atau belum selesai ditagging'], 400);
                }
                $dipakai = DB::table('btor_order')->where('idbtor', '!=', $b->id)->whereIn('idadopsi', $ids)->pluck('idadopsi');
                if ($dipakai->isNotEmpty()) {
                    return response()->json(['value' => '400', 'pesan' => 'Ada order yang sudah masuk BTOR lain'], 400);
                }
            }
            BtorOrder::where('idbtor', $b->id)->delete();
            foreach ($ids as $idadopsi) {
                $o = new BtorOrder();
                $o->idbtor = $b->id;
                $o->idadopsi = $idadopsi;
                $o->save();
            }
        }
        if ($request->has('status')) {
            $status = trim((string)$request->input('status'));
            if (!in_array($status, ['draft', 'terkirim'])) {
                return response()->json(['value' => '400', 'pesan' => 'Status tidak valid'], 400);
            }
            if ($status === 'terkirim' && $b->status !== 'terkirim' && $b->status !== 'disetujui') {
                if (trim((string)$b->judul) === '' || trim((string)$b->isi) === '' || BtorOrder::where('idbtor', $b->id)->count() === 0) {
                    return response()->json(['value' => '400', 'pesan' => 'Judul, catatan kegiatan, dan minimal satu order wajib diisi sebelum dikirim'], 400);
                }
                $b->catatan_revisi = null;
                $this->catatRiwayatBtor($b->id, 'dikirim', null, $b->idpetugas);
            }
            $b->status = $status;
        }
        $b->save();
        return response()->json(['value' => '200', 'pesan' => 'Success', 'status' => $b->status]);
    }

    public function hapusbtor(Request $request){
        $b = Btor::find($request->id);
        if (!$b) {
            return response()->json(['value' => '404', 'pesan' => 'BTOR tidak ditemukan'], 404);
        }
        // urutan penting: btor_order wajib bersih agar UNIQUE idadopsi lepas
        BtorOrder::where('idbtor', $b->id)->delete();
        foreach (BtorMemo::where('idbtor', $b->id)->get() as $mm) {
            if (!empty($mm->bukti_pencairan)) {
                $path = base_path('public/upload/memo/' . basename($mm->bukti_pencairan));
                if (is_file($path)) @unlink($path);
            }
        }
        BtorMemo::where('idbtor', $b->id)->delete();
        BtorRiwayat::where('idbtor', $b->id)->delete();
        $b->delete();
        return response()->json(['value' => '200', 'pesan' => 'Success']);
    }

    public function approvebtor(Request $request){
        $b = Btor::find($request->id);
        if (!$b) {
            return response()->json(['value' => '404', 'pesan' => 'BTOR tidak ditemukan'], 404);
        }
        if ($b->status === 'disetujui') {
            return response()->json(['value' => '200', 'pesan' => 'Success', 'status' => $b->status]);
        }
        if ($b->status !== 'terkirim') {
            return response()->json(['value' => '400', 'pesan' => 'Hanya BTOR terkirim yang bisa diverifikasi'], 400);
        }
        if (BtorOrder::where('idbtor', $b->id)->count() === 0) {
            return response()->json(['value' => '400', 'pesan' => 'BTOR belum memuat order tagging'], 400);
        }
        if (((float)$b->dana) <= 0) {
            return response()->json(['value' => '400', 'pesan' => 'Dana BTOR belum diisi'], 400);
        }
        if (trim((string)$b->isi) === '') {
            return response()->json(['value' => '400', 'pesan' => 'Catatan kegiatan belum diisi'], 400);
        }
        $b->status = 'disetujui';
        $b->save();
        $this->catatRiwayatBtor($b->id, 'verifikasi', null, (int)$request->input('oleh') ?: null);
        return response()->json(['value' => '200', 'pesan' => 'Success', 'status' => $b->status]);
    }

    public function revisibtor(Request $request){
        $b = Btor::find($request->id);
        if (!$b) {
            return response()->json(['value' => '404', 'pesan' => 'BTOR tidak ditemukan'], 404);
        }
        if ($b->status === 'disetujui') {
            return response()->json(['value' => '400', 'pesan' => 'BTOR sudah diverifikasi dan tidak bisa diminta revisi'], 400);
        }
        $catatan = trim((string)$request->input('catatan'));
        if ($catatan === '') {
            return response()->json(['value' => '400', 'pesan' => 'Catatan revisi wajib diisi'], 400);
        }
        $b->status = 'revisi';
        $b->catatan_revisi = $catatan;
        $b->save();
        $this->catatRiwayatBtor($b->id, 'revisi', $catatan, (int)$request->input('oleh') ?: null);
        return response()->json(['value' => '200', 'pesan' => 'Success', 'status' => $b->status]);
    }

    // Terbitkan Memo Pencairan memorandum (format dari/kepada/proyek/isi) —
    // hanya untuk BTOR terverifikasi.
    public function tambahmemobtor(Request $request){
        $olehMemo = (int)$request->input('oleh') ?: null;
        if (!$olehMemo || !in_array('memo', $this->izinMember($olehMemo), true)) {
            return response()->json(['value' => '403', 'pesan' => 'Tidak punya izin menerbitkan memo'], 403);
        }
        $b = Btor::find($request->input('idbtor'));
        if (!$b) {
            return response()->json(['value' => '404', 'pesan' => 'BTOR tidak ditemukan'], 404);
        }
        if ($b->status !== 'disetujui') {
            return response()->json(['value' => '400', 'pesan' => 'BTOR harus diverifikasi dulu sebelum memo diterbitkan'], 400);
        }
        if (BtorMemo::where('idbtor', $b->id)->exists()) {
            return response()->json(['value' => '400', 'pesan' => 'Memo untuk BTOR ini sudah diterbitkan'], 400);
        }
        $jumlah = $this->parseRupiah($request->input('jumlah'));
        if ($jumlah <= 0) {
            return response()->json(['value' => '400', 'pesan' => 'Jumlah dana tidak valid'], 400);
        }
        $penerima = trim((string)$request->input('penerima'));
        if ($penerima === '') {
            return response()->json(['value' => '400', 'pesan' => 'Penerima dana wajib diisi'], 400);
        }
        $tanggal = trim((string)$request->input('tanggal')) ?: now()->toDateString();
        $statusPencairan = trim((string)$request->input('status_pencairan')) ?: 'menunggu';
        if (!in_array($statusPencairan, ['menunggu', 'diproses', 'dicairkan'])) {
            return response()->json(['value' => '400', 'pesan' => 'Status pencairan tidak valid'], 400);
        }

        $m = new BtorMemo();
        $m->idbtor = $b->id;
        $m->nomor = 'TEMP-' . uniqid();
        $m->tanggal = $tanggal;
        $m->dari = trim((string)$request->input('dari')) ?: null;
        $m->kepada = trim((string)$request->input('kepada')) ?: null;
        $m->proyek = trim((string)$request->input('proyek')) ?: null;
        $m->isi = trim((string)$request->input('isi')) ?: null;
        $m->jumlah = $jumlah;
        $m->penerima = $penerima;
        $m->bank = trim((string)$request->input('bank')) ?: null;
        $m->norek = trim((string)$request->input('norek')) ?: null;
        $m->keperluan = trim((string)$request->input('keperluan')) ?: null;
        $m->ttd_nama = trim((string)$request->input('ttd_nama')) ?: null;
        $m->ttd_jabatan = trim((string)$request->input('ttd_jabatan')) ?: null;
        $m->status_pencairan = $statusPencairan;
        $m->catatan_pencairan = trim((string)$request->input('catatan_pencairan')) ?: null;
        $m->created_by = (int)$request->input('oleh') ?: null;
        $m->save();
        // Nomor final memakai id baris → dijamin unik tanpa race count.
        $m->nomor = 'MEMO/' . date('Y', strtotime($tanggal)) . '/' . str_pad((string)$m->id, 4, '0', STR_PAD_LEFT);
        $m->save();

        $this->catatRiwayatBtor($b->id, 'memo', $m->nomor, (int)$request->input('oleh') ?: null);
        return response()->json(['value' => '200', 'pesan' => 'Success', 'id' => $m->id, 'nomor' => $m->nomor]);
    }

    public function editmemobtor(Request $request){
        $olehMemo = (int)$request->input('oleh') ?: null;
        if (!$olehMemo || !in_array('memo', $this->izinMember($olehMemo), true)) {
            return response()->json(['value' => '403', 'pesan' => 'Tidak punya izin memo'], 403);
        }
        $m = BtorMemo::find($request->id);
        if (!$m) {
            return response()->json(['value' => '404', 'pesan' => 'Memo tidak ditemukan'], 404);
        }
        if ($request->filled('tanggal')) $m->tanggal = trim((string)$request->input('tanggal'));
        if ($request->has('dari')) $m->dari = trim((string)$request->input('dari')) ?: null;
        if ($request->has('kepada')) $m->kepada = trim((string)$request->input('kepada')) ?: null;
        if ($request->has('proyek')) $m->proyek = trim((string)$request->input('proyek')) ?: null;
        if ($request->has('isi')) $m->isi = trim((string)$request->input('isi')) ?: null;
        if ($request->has('jumlah')) {
            $jumlah = $request->filled('jumlah') ? $this->parseRupiah($request->input('jumlah')) : $m->jumlah;
            if ($jumlah <= 0) {
                return response()->json(['value' => '400', 'pesan' => 'Jumlah dana tidak valid'], 400);
            }
            $m->jumlah = $jumlah;
        }
        if ($request->filled('penerima')) $m->penerima = trim((string)$request->input('penerima'));
        if ($request->has('bank')) $m->bank = trim((string)$request->input('bank')) ?: null;
        if ($request->has('norek')) $m->norek = trim((string)$request->input('norek')) ?: null;
        if ($request->has('keperluan')) $m->keperluan = trim((string)$request->input('keperluan')) ?: null;
        if ($request->has('ttd_nama')) $m->ttd_nama = trim((string)$request->input('ttd_nama')) ?: null;
        if ($request->has('ttd_jabatan')) $m->ttd_jabatan = trim((string)$request->input('ttd_jabatan')) ?: null;
        if ($request->has('catatan_pencairan')) $m->catatan_pencairan = trim((string)$request->input('catatan_pencairan')) ?: null;
        if ($request->filled('status_pencairan')) {
            $statusPencairan = trim((string)$request->input('status_pencairan'));
            if (!in_array($statusPencairan, ['menunggu', 'diproses', 'dicairkan'])) {
                return response()->json(['value' => '400', 'pesan' => 'Status pencairan tidak valid'], 400);
            }
            if ($statusPencairan !== $m->status_pencairan) {
                $m->status_pencairan = $statusPencairan;
                $this->catatRiwayatBtor($m->idbtor, 'pencairan', $statusPencairan, (int)$request->input('oleh') ?: null);
            }
        }
        $m->save();
        return response()->json(['value' => '200', 'pesan' => 'Success', 'status_pencairan' => $m->status_pencairan]);
    }

    // Unggah bukti transfer pencairan dana memo (khusus role ber-izin memo).
    // Satu memo satu bukti; mengunggah ulang mengganti file lama.
    public function uploadbuktimemo(Request $request){
        $olehMemo = (int)$request->input('oleh') ?: null;
        if (!$olehMemo || !in_array('memo', $this->izinMember($olehMemo), true)) {
            return response()->json(['value' => '403', 'pesan' => 'Tidak punya izin memo'], 403);
        }
        $m = BtorMemo::find($request->id);
        if (!$m) {
            return response()->json(['value' => '404', 'pesan' => 'Memo tidak ditemukan'], 404);
        }
        if (!$request->hasFile('foto')) {
            return response()->json(['value' => '400', 'pesan' => 'File bukti wajib diisi'], 400);
        }
        [$url, $err] = $this->prosesUploadFoto($request, 'memo', 'id');
        if ($err) return $err;
        if ($url === null) {
            return response()->json(['value' => '400', 'pesan' => 'File bukti wajib diisi'], 400);
        }
        if (!empty($m->bukti_pencairan)) {
            $lama = base_path('public/upload/memo/' . basename($m->bukti_pencairan));
            if (is_file($lama)) @unlink($lama);
        }
        $m->bukti_pencairan = $url;
        $m->save();
        $this->catatRiwayatBtor($m->idbtor, 'bukti', $m->nomor, $olehMemo);
        return response()->json(['value' => '200', 'pesan' => 'Success', 'url' => $url]);
    }

    // ===================== Pencatatan Keuangan (pembayaran pohon tagging) =====================
    // Daftar pohon "sudah ditagging" — kriteria IDENTIK halaman Order Tagging
    // web (order terverifikasi + ada foto tagging pada siklus adopsi ini ATAU
    // proses selesai) — dihitung HIDUP dari data, jadi begitu petugas mencatat
    // tagging, pohon otomatis muncul di halaman pembayaran tanpa input ulang.
    // Penerima default = petugas/admin desa yang ditugaskan di desa pohon itu.
    public function pembayaranlist(Request $request){
        $rows = DB::table('data_adopsi as a')
            ->join('confirmation as c', 'c.invoice', '=', 'a.invoice')
            ->leftJoin(DB::raw('(SELECT idpohon, MIN(id) AS pmin_id FROM data_pohon GROUP BY idpohon) pmin'), 'pmin.idpohon', '=', 'a.idpohon')
            ->leftJoin('data_pohon as p', 'p.id', '=', 'pmin.pmin_id')
            ->leftJoin('pembayaran_tagging as pt', 'pt.idadopsi', '=', 'a.id')
            ->where('c.confirmation', 'yes')
            ->where(function ($q) {
                $q->where('a.proses', 3)
                  ->orWhereExists(function ($sub) {
                      $sub->select(DB::raw(1))->from('foto_tagging as f')->whereColumn('f.idadopsi', 'a.id');
                  });
            })
            ->groupBy('a.id')
            ->orderByDesc('a.id')
            ->get([
                'a.id as idadopsi',
                'a.idpohon',
                'a.invoice',
                'a.nama',
                'a.price',
                'a.proses',
                'a.tgl_adopt',
                'a.desa',
                DB::raw('MIN(p.localname) as localname'),
                DB::raw('(SELECT COUNT(*) FROM foto_tagging f2 WHERE f2.idadopsi = a.id) as jml_foto'),
                DB::raw('(SELECT MAX(f3.tanggal) FROM foto_tagging f3 WHERE f3.idadopsi = a.id) as tgl_tagging'),
                DB::raw('MIN(pt.id) as bayar_id'),
                DB::raw('MIN(pt.penerima) as bayar_penerima'),
                DB::raw('MIN(pt.jumlah) as bayar_jumlah'),
                DB::raw('MIN(pt.tanggal) as bayar_tanggal'),
                DB::raw('MIN(pt.metode) as bayar_metode'),
                DB::raw('MIN(pt.catatan) as bayar_catatan'),
            ]);

        $petugasMap = [];
        foreach (DB::table('desa_petugas as dp')
            ->join('desa as d', 'd.id', '=', 'dp.iddesa')
            ->join('member as m', 'm.id', '=', 'dp.idpetugas')
            ->get(['d.nama', 'm.name']) as $r) {
            $petugasMap[$r->nama] = isset($petugasMap[$r->nama]) ? $petugasMap[$r->nama] . ', ' . $r->name : $r->name;
        }

        $items = [];
        foreach ($rows as $k) {
            $b['idadopsi'] = $k->idadopsi;
            $b['idpohon'] = $k->idpohon;
            $b['invoice'] = $k->invoice;
            $b['nama'] = $k->nama;
            $b['price'] = $k->price;
            $b['proses'] = $k->proses;
            $b['tgl_adopt'] = $k->tgl_adopt;
            $b['desa'] = $k->desa;
            $b['localname'] = $k->localname ?: $k->idpohon;
            $b['jml_foto'] = (int)$k->jml_foto;
            $b['tgl_tagging'] = $k->tgl_tagging;
            $b['petugas_desa'] = isset($petugasMap[$k->desa]) ? $petugasMap[$k->desa] : '';
            $b['dibayar'] = $k->bayar_id ? true : false;
            $b['pembayaran'] = $k->bayar_id ? [
                'id' => $k->bayar_id,
                'penerima' => $k->bayar_penerima,
                'jumlah' => $k->bayar_jumlah,
                'tanggal' => $k->bayar_tanggal,
                'metode' => $k->bayar_metode,
                'catatan' => $k->bayar_catatan,
            ] : null;
            array_push($items, $b);
        }
        return response()->json(['value' => 200, 'data' => $items]);
    }

    public function tambahpembayaran(Request $request){
        $adopsi = Dataadopsi::find($request->idadopsi);
        if (!$adopsi) {
            return response()->json(['value' => 404, 'pesan' => 'Data adopsi tidak ditemukan'], 404);
        }
        $conf = Confirmasi::where('invoice', $adopsi->invoice)->first();
        if (!$conf || $conf->confirmation !== 'yes') {
            return response()->json(['value' => 400, 'pesan' => 'Order belum terverifikasi'], 400);
        }
        $tagged = $adopsi->proses == 3 || Fototaging::where('idadopsi', $adopsi->id)->exists();
        if (!$tagged) {
            return response()->json(['value' => 400, 'pesan' => 'Pohon ini belum ditagging'], 400);
        }
        if (Pembayarantagging::where('idadopsi', $adopsi->id)->exists()) {
            return response()->json(['value' => 409, 'pesan' => 'Pembayaran pohon ini sudah tercatat'], 409);
        }
        $jumlah = (int)$request->input('jumlah');
        if ($jumlah <= 0) {
            return response()->json(['value' => 400, 'pesan' => 'Jumlah pembayaran tidak valid'], 400);
        }
        $tanggal = trim((string)$request->input('tanggal'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return response()->json(['value' => 400, 'pesan' => 'Tanggal tidak valid (YYYY-MM-DD)'], 400);
        }

        $penerima = trim((string)$request->input('penerima'));
        if ($penerima === '') {
            $petugas = DB::table('desa_petugas as dp')
                ->join('desa as d', 'd.id', '=', 'dp.iddesa')
                ->join('member as m', 'm.id', '=', 'dp.idpetugas')
                ->where('d.nama', $adopsi->desa)
                ->pluck('m.name');
            $penerima = $petugas->implode(', ');
        }
        if ($penerima === '') {
            return response()->json(['value' => 400, 'pesan' => 'Belum ada petugas yang ditugaskan di desa pohon ini — isi penerima secara manual'], 400);
        }

        $pt = new Pembayarantagging();
        $pt->idadopsi = $adopsi->id;
        $pt->penerima = mb_substr($penerima, 0, 150);
        $pt->jumlah = $jumlah;
        $pt->tanggal = $tanggal;
        $pt->metode = trim((string)$request->input('metode')) ?: 'Tunai';
        $pt->catatan = trim((string)$request->input('catatan')) ?: null;
        $pt->created_by = $request->iduser ?: null;
        $pt->save();
        return response()->json(['value' => 200, 'pesan' => 'Success', 'id' => $pt->id]);
    }

    public function editpembayaran(Request $request){
        $pt = Pembayarantagging::find($request->id);
        if (!$pt) {
            return response()->json(['value' => 404, 'pesan' => 'Pembayaran tidak ditemukan'], 404);
        }
        if ($request->filled('jumlah')) {
            $jumlah = (int)$request->input('jumlah');
            if ($jumlah <= 0) {
                return response()->json(['value' => 400, 'pesan' => 'Jumlah pembayaran tidak valid'], 400);
            }
            $pt->jumlah = $jumlah;
        }
        if ($request->filled('tanggal') && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$request->input('tanggal'))) {
            $pt->tanggal = $request->input('tanggal');
        }
        if ($request->filled('penerima')) $pt->penerima = mb_substr(trim((string)$request->input('penerima')), 0, 150);
        if ($request->filled('metode')) $pt->metode = trim((string)$request->input('metode'));
        $pt->catatan = $request->filled('catatan') ? trim((string)$request->input('catatan')) : $pt->catatan;
        $pt->save();
        return response()->json(['value' => 200, 'pesan' => 'Success']);
    }

    public function hapuspembayaran(Request $request){
        $pt = Pembayarantagging::find($request->id);
        if (!$pt) {
            return response()->json(['value' => 404, 'pesan' => 'Pembayaran tidak ditemukan'], 404);
        }
        $pt->delete();
        return response()->json(['value' => 200, 'pesan' => 'Success']);
    }

    public function getUser()
        {

        	$data=User::select("*")
        	->orderBy("created_at")
         ->get();
         
          if (count($data) > 0) {
            $items = array();
            foreach ($data as $item) {
              $b['name'] = $item->name;
            
              array_push($items, $b);
            }
            return response()->json($items);
          } else {
            $items = array();
            array_push($items);
            return response()->json($items);
          }
        }

  // ===== Mitra (partner adopsi) =====
  public function mitralist(){
    $data = Mitra::orderBy('nama')->get()->map(function ($m) {
      $akun = Member::where('mitra_id', $m->id)->first(['id','name','emaile','aktif']);
      $m->akun = $akun ? ['id'=>$akun->id,'name'=>$akun->name,'emaile'=>$akun->emaile,'aktif'=>(int)$akun->aktif] : null;
      return $m;
    });
    return response()->json($data);
  }

  public function tambahmitra(Request $request){
    $nama = trim((string) $request->input('nama'));
    if ($nama === '') {
      return response()->json(['value'=>'400','pesan'=>'Nama mitra wajib diisi'], 400);
    }
    $slug = trim((string) $request->input('slug'));
    if ($slug === '') { $slug = \Illuminate\Support\Str::slug($nama); }
    if (Mitra::where('slug', $slug)->exists()) {
      return response()->json(['value'=>'409','pesan'=>'Slug mitra sudah dipakai'], 409);
    }
    $m = new Mitra();
    $m->nama = $nama;
    $m->slug = $slug;
    $m->logo = $request->input('logo');
    $m->tagging_template = $request->input('tagging_template');
    $m->cert_template_id = $request->input('cert_template_id') ? (int)$request->input('cert_template_id') : null;
    $m->aktif = (int) $request->input('aktif', 1);
    $m->save();
    return response()->json(['value'=>'200','pesan'=>'Mitra ditambahkan','id'=>$m->id]);
  }

  public function editmitra(Request $request){
    $id = (int) $request->input('id');
    $m = Mitra::find($id);
    if (!$m) return response()->json(['value'=>'404','pesan'=>'Mitra tidak ditemukan'], 404);
    if ($request->filled('nama')) $m->nama = trim((string)$request->input('nama'));
    if ($request->filled('slug')) {
      $slug = trim((string)$request->input('slug'));
      if (Mitra::where('slug',$slug)->where('id','!=',$id)->exists()) {
        return response()->json(['value'=>'409','pesan'=>'Slug mitra sudah dipakai'], 409);
      }
      $m->slug = $slug;
    }
    if ($request->has('logo')) $m->logo = $request->input('logo');
    if ($request->has('tagging_template')) $m->tagging_template = $request->input('tagging_template');
    if ($request->has('cert_template_id')) {
      $m->cert_template_id = $request->input('cert_template_id') ? (int)$request->input('cert_template_id') : null;
    }
    if ($request->has('aktif')) $m->aktif = (int)$request->input('aktif');
    $m->save();
    return response()->json(['value'=>'200','pesan'=>'Mitra diperbarui']);
  }

  public function hapusmitra(Request $request){
    $id = (int) $request->input('id');
    $m = Mitra::find($id);
    if (!$m) return response()->json(['value'=>'404','pesan'=>'Mitra tidak ditemukan'], 404);
    if (\App\Models\Dataadopsi::where('mitra_id',$id)->exists() || \App\Models\Pohon::where('mitra_id',$id)->exists()) {
      return response()->json(['value'=>'409','pesan'=>'Mitra masih memiliki pohon/adopsi terkait — lepas dulu'], 409);
    }
    $m->delete();
    return response()->json(['value'=>'200','pesan'=>'Mitra dihapus']);
  }

  public function tahanpohonmitra(Request $request){
    $this->bukaBekuKedaluwarsa();
    $mitraId = (int) $request->input('mitra_id');
    $mitra = Mitra::find($mitraId);
    if (!$mitra) return response()->json(['value'=>'404','pesan'=>'Mitra tidak ditemukan'], 404);
    $kodeList = collect(preg_split('/[\s,]+/', trim((string)$request->input('idpohon'))))
      ->map(fn($c)=>trim($c))->filter()->unique()->values();
    if ($kodeList->isEmpty()) return response()->json(['value'=>'400','pesan'=>'Kode pohon wajib diisi'], 400);
    $jumlah = 0; $gagal = [];
    foreach ($kodeList as $kode) {
      $p = Pohon::where('idpohon', $kode)->first();
      if (!$p || !$this->pohonBisaDiadopsi($p)) { $gagal[] = $kode; continue; }
      $p->adopted = 'reserved';
      $p->mitra_id = $mitraId;
      $p->reserved_name = $mitra->nama;
      $p->reserved_at = now();
      $p->tgl_pesan = date('Y-m-d');
      $p->update();
      $jumlah++;
    }
    if ($jumlah === 0) return response()->json(['value'=>'409','pesan'=>'Tidak ada pohon yang bisa ditahan: '.implode(', ',$gagal)], 409);
    return response()->json(['value'=>'200','jumlah'=>$jumlah,'dilewati'=>count($gagal),'pesan'=>$jumlah.' pohon ditahan untuk '.$mitra->nama]);
  }

  public function lepaspohonmitra(Request $request){
    $kode = trim((string)$request->input('idpohon'));
    $p = Pohon::where('idpohon', $kode)->first();
    if (!$p) return response()->json(['value'=>'404','pesan'=>'Pohon tidak ditemukan'],404);
    if ((int)($p->mitra_id ?? 0) === 0) return response()->json(['value'=>'409','pesan'=>'Pohon bukan milik mitra'],409);
    if ($p->adopted === 'adopted') return response()->json(['value'=>'409','pesan'=>'Pohon sudah diadopsi — tidak bisa dilepas'],409);
    $p->adopted = 'available';
    $p->mitra_id = null;
    $p->reserved_name = null;
    $p->reserved_at = null;
    $p->tgl_pesan = null;
    $p->update();
    return response()->json(['value'=>'200','pesan'=>'Pohon dilepas dari mitra']);
  }


  // ===== Input adopsi dari data mitra (Jejakin dst.) =====
  // Payload: mitra_id + items (JSON string) = [{idpohon, nama, dur, tgl_adopt, memo}].
  // Pre-paid: langsung confirmation='yes', sertifikat diterbitkan, pohon adopted='adopted'.
  public function inputadopsimitra(Request $request){
    $this->bukaBekuKedaluwarsa();
    $mitraId = (int) $request->input('mitra_id');
    $mitra = Mitra::find($mitraId);
    if (!$mitra) {
      return response()->json(['value'=>'404','pesan'=>'Mitra tidak ditemukan'], 404);
    }
    $itemsRaw = $request->input('items');
    $programId = $request->input('program_id') ? (int)$request->input('program_id') : null;
    $items = is_string($itemsRaw) ? json_decode($itemsRaw, true) : $itemsRaw;
    if (!is_array($items) || count($items) === 0) {
      return response()->json(['value'=>'400','pesan'=>'Daftar adopsi kosong'], 400);
    }

    $adminId = (int) $request->input('iduser', 0);
    $today = date('Y-m-d');
    $valid = []; $errors = [];
    foreach ($items as $it) {
      $kode = strtoupper(trim((string)($it['idpohon'] ?? '')));
      $nama = mb_substr(trim((string)($it['nama'] ?? '')), 0, 255);
      $dur = max(1, min(10, (int)($it['dur'] ?? 1)));
      $tglAdopt = trim((string)($it['tgl_adopt'] ?? ''));
      if ($tglAdopt === '') $tglAdopt = $today;
      $memo = mb_substr(trim((string)($it['memo'] ?? '')), 0, 255);
      if ($kode === '' || $nama === '') { $errors[] = ['idpohon'=>$kode,'pesan'=>'Kode/nama wajib']; continue; }
      $p = Pohon::where('idpohon', $kode)->first();
      if (!$p) { $errors[] = ['idpohon'=>$kode,'pesan'=>'Pohon tidak ditemukan']; continue; }
      $punyaHold = DB::table('mitra_hold_request')
        ->where('idpohon', $kode)
        ->where('mitra_id', $mitraId)
        ->where('status', 'approved')
        ->exists();
      if ((int)($p->mitra_id ?? 0) !== $mitraId && !$punyaHold) {
        $errors[] = ['idpohon'=>$kode,'pesan'=>'Pohon bukan milik mitra ini']; continue;
      }
      if ($p->adopted === 'adopted') {
        $errors[] = ['idpohon'=>$kode,'pesan'=>'Pohon sudah diadopsi']; continue;
      }
      $email = mb_substr(strtolower(trim((string)($it['email'] ?? ''))), 0, 150);
      if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = ['idpohon'=>$kode,'pesan'=>'Email pengadopsi wajib diisi & format valid']; continue;
      }
      $valid[] = ['pohon'=>$p,'nama'=>$nama,'dur'=>$dur,'tgl_adopt'=>$tglAdopt,'memo'=>$memo,'email'=>$email];
    }
    if (count($valid) === 0) {
      return response()->json(['value'=>'409','pesan'=>'Tidak ada adopsi valid','errors'=>$errors], 409);
    }

    $total = 0;
    foreach ($valid as $v) $total += ((int)($v['pohon']->harga ?? 0)) * $v['dur'];

    DB::beginTransaction();
    try {
      $invoice = $this->buatInvoiceAcak();
      $konf = new Confirmasi();
      $konf->invoice = $invoice;
      $konf->tgl_pesan = $today;
      $memberMitra = Member::where('mitra_id', $mitraId)->first();
      $konf->idpengasuh = $memberMitra ? (int) $memberMitra->id : 0;
      $konf->name = $mitra->nama;
      $konf->email = '';
      $konf->methode = 'Mitra';
      $konf->cur = 'IDR';
      $konf->price = $total;
      $konf->tanggal = $today;
      $konf->jml_pohon = count(array_unique(array_map(fn($v) => $v['pohon']->idpohon, $valid))); // pohon unik, bukan jumlah pengadopsi
      $konf->confirmation = 'no';
      $konf->confirmationBy = null;
      $konf->foto = null;
      $konf->save();

      foreach ($valid as $v) {
        $p = $v['pohon'];
        $adopsi = new Dataadopsi();
        $adopsi->idpohon = $p->idpohon;
        $adopsi->desa = $p->desa;
        $adopsi->pengasuh = 0;
        $adopsi->nama = $v['nama'];
        $adopsi->email = $v['email'] ?? null;
        $adopsi->price = ((int)($p->harga ?? 0)) * $v['dur'];
        $adopsi->cur = 'IDR';
        $adopsi->methode = 'Transfer';
        $adopsi->tgl_adopt = $v['tgl_adopt'];
        $adopsi->gfrom = 0;
        $adopsi->certnum = '';
        $adopsi->memo = $v['memo'];
        $adopsi->admin = 1;
        $adopsi->proses = 1;
        $adopsi->invoice = $invoice;
        $adopsi->dur = $v['dur'];
        $adopsi->mitra_id = $mitraId;
        $adopsi->program_id = $programId;
        $holdSekarang = DB::table('mitra_hold_request')
          ->where('idpohon', $p->idpohon)
          ->where('mitra_id', $mitraId)
          ->where('status', 'approved')
          ->orderByDesc('id')
          ->first();
        $adopsi->pesanan_id = $holdSekarang ? $holdSekarang->idpesanan : null;
        $adopsi->tgl_exp = date('Y-m-d', strtotime("+".$v['dur']." year", strtotime($v['tgl_adopt'])));
        $adopsi->save();

        $p->adopted = 'reserved';
        $p->mitra_id = $mitraId;
        $p->update();
      }
      // Kurangi sisa pohon pada pesanan asal.
      $perOrder = [];
      foreach ($valid as $v) {
        $hold = DB::table('mitra_hold_request')
          ->where('idpohon', $v['pohon']->idpohon)->where('mitra_id', $mitraId)
          ->where('status', 'approved')->orderByDesc('id')->first();
        if ($hold && $hold->idpesanan) {
          $pid = (int) $hold->idpesanan;
          $perOrder[$pid] = ($perOrder[$pid] ?? 0) + 1;
        }
      }
      $this->hitungUlangTeradopsi(array_keys($perOrder));
      $this->isiCertnum($invoice);
      DB::commit();
    } catch (\Throwable $e) {
      DB::rollBack();
      Log::error('inputadopsimitra gagal: '.$e->getMessage());
      return response()->json(['value'=>'500','pesan'=>'Gagal input adopsi: '.$e->getMessage()], 500);
    }

    return response()->json([
      'value'=>'200',
      'invoice'=>$invoice,
      'id'=>$konf->id,
      'jumlah'=>count($valid),
      'dilewati'=>count($errors),
      'errors'=>$errors,
      'pesan'=>count($valid).' adopsi mitra dicatat, sertifikat diterbitkan.',
    ]);
  }


  // ===== Akun Mitra (self-service) =====
  public function setmembermitra(Request $request){
    $idMember = (int) $request->input('idmember');
    $idMitra = $request->input('mitra_id');
    $m = Member::find($idMember);
    if (!$m) return response()->json(['value'=>'404','pesan'=>'Member tidak ditemukan'], 404);
    if ($idMitra === null || $idMitra === '' || (int)$idMitra === 0) {
      $m->mitra_id = null;
    } else {
      if (!Mitra::find((int)$idMitra)) return response()->json(['value'=>'404','pesan'=>'Mitra tidak ditemukan'], 404);
      $m->mitra_id = (int) $idMitra;
    }
    $m->save();
    return response()->json(['value'=>'200','pesan'=>'Akun mitra diperbarui']);
  }

  public function mitramyinfo(Request $request){
    $idMember = (int) $request->input('idmember');
    $m = Member::find($idMember);
    if (!$m || !(int)($m->mitra_id ?? 0)) {
      return response()->json(['value'=>'404','pesan'=>'Akun bukan mitra'], 404);
    }
    $mitra = Mitra::find($m->mitra_id);
    if (!$mitra) return response()->json(['value'=>'404','pesan'=>'Mitra tidak ditemukan'], 404);
    return response()->json([
      'value' => '200',
      'member' => ['id'=>$m->id,'name'=>$m->name,'emaile'=>$m->emaile],
      'mitra' => ['id'=>$mitra->id,'nama'=>$mitra->nama,'slug'=>$mitra->slug,'logo'=>$mitra->logo,'tagging_template'=>$mitra->tagging_template,'aktif'=>(int)$mitra->aktif,'alamat'=>$mitra->alamat,'nama_pj'=>$mitra->nama_pj,'email'=>$mitra->email,'hp'=>$mitra->hp],
    ]);
  }

  // Request hold pohon oleh mitra (status pending, menunggu approval admin).
  public function mitrarequesthold(Request $request){
    $idMember = (int) $request->input('idmember');
    $m = Member::find($idMember);
    if (!$m || !(int)($m->mitra_id ?? 0)) {
      return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
    }
    $mitraId = (int) $m->mitra_id;
    $kodeList = collect(preg_split('/[\s,]+/', trim((string)$request->input('idpohon'))))
      ->map(fn($c)=>trim($c))->filter()->unique()->values();
    if ($kodeList->isEmpty()) {
      return response()->json(['value'=>'400','pesan'=>'Kode pohon wajib diisi'], 400);
    }
    $jumlah = 0; $gagal = [];
    foreach ($kodeList as $kode) {
      $p = Pohon::where('idpohon', $kode)->first();
      if (!$p || !$this->pohonBisaDiadopsi($p)) { $gagal[] = $kode; continue; }
      DB::table('mitra_hold_request')->insert([
        'mitra_id' => $mitraId,
        'idmember' => $idMember,
        'idpohon' => $kode,
        'status' => 'pending',
        'created_at' => now(),
        'updated_at' => now(),
      ]);
      $jumlah++;
    }
    if ($jumlah === 0) {
      return response()->json(['value'=>'409','pesan'=>'Tidak ada pohon yang bisa direquest: '.implode(', ',$gagal)], 409);
    }
    return response()->json(['value'=>'200','jumlah'=>$jumlah,'dilewati'=>count($gagal),'pesan'=>$jumlah.' request hold dikirim, menunggu approval admin.']);
  }

  public function mitramyrequests(Request $request){
    $idMember = (int) $request->input('idmember');
    $m = Member::find($idMember);
    if (!$m || !(int)($m->mitra_id ?? 0)) {
      return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
    }
    $rows = DB::table('mitra_hold_request')
      ->where('idmember', $idMember)
      ->orderByDesc('id')
      ->get();
    return response()->json($rows);
  }

  // Admin: daftar request hold pending (semua mitra).
  public function mitrapendingholds(){
    $rows = DB::table('mitra_hold_request as r')
      ->join('mitra as m', 'm.id', '=', 'r.mitra_id')
      ->join('member as u', 'u.id', '=', 'r.idmember')
      ->where('r.status', 'pending')
      ->select('r.*', 'm.nama as mitra_nama', 'u.name as member_nama')
      ->orderBy('r.id')
      ->get();
    return response()->json($rows);
  }

  // Admin: approve request hold → pohon jadi milik mitra (status MITRA).
  public function mitraapprovehold(Request $request){
    $reqId = (int) $request->input('id');
    $adminId = (int) $request->input('iduser', 0);
    $row = DB::table('mitra_hold_request')->where('id', $reqId)->where('status', 'pending')->first();
    if (!$row) return response()->json(['value'=>'404','pesan'=>'Request tidak ditemukan / sudah diproses'], 404);
    $p = Pohon::where('idpohon', $row->idpohon)->first();
    if (!$p || !$this->pohonBisaDiadopsi($p)) {
      DB::table('mitra_hold_request')->where('id', $reqId)->update(['status'=>'rejected','updated_at'=>now()]);
      return response()->json(['value'=>'409','pesan'=>'Pohon tidak lagi tersedia'], 409);
    }
    $p->adopted = 'reserved';
    $p->mitra_id = $row->mitra_id;
    $p->reserved_name = DB::table('mitra')->where('id', $row->mitra_id)->value('nama');
    $p->reserved_at = now();
    $p->tgl_pesan = date('Y-m-d');
    $p->update();
    DB::table('mitra_hold_request')->where('id', $reqId)->update([
      'status' => 'approved',
      'approved_by' => $adminId,
      'approved_at' => now(),
      'updated_at' => now(),
    ]);
    return response()->json(['value'=>'200','pesan'=>'Request hold disetujui']);
  }

  // Admin: reject request hold → pohon tetap tersedia.
  public function mitrarejecthold(Request $request){
    $reqId = (int) $request->input('id');
    $row = DB::table('mitra_hold_request')->where('id', $reqId)->where('status', 'pending')->first();
    if (!$row) return response()->json(['value'=>'404','pesan'=>'Request tidak ditemukan / sudah diproses'], 404);
    DB::table('mitra_hold_request')->where('id', $reqId)->update(['status'=>'rejected','updated_at'=>now()]);
    return response()->json(['value'=>'200','pesan'=>'Request hold ditolak']);
  }

  // Mitra: daftar adopsi milik mitra (scoping by mitra_id).
  public function mitramyadopsi(Request $request){
    $idMember = (int) $request->input('idmember');
    $m = Member::find($idMember);
    if (!$m || !(int)($m->mitra_id ?? 0)) {
      return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
    }
    $rows = Dataadopsi::join(
        DB::raw('(SELECT idpohon, MIN(id) AS pmin_id FROM data_pohon GROUP BY idpohon) pmin'),
        'data_adopsi.idpohon', '=', 'pmin.idpohon')
      ->join('data_pohon', 'data_pohon.id', '=', 'pmin.pmin_id')
      ->where('data_adopsi.mitra_id', $m->mitra_id)
      ->orderByDesc('data_adopsi.id')
      ->get(['data_adopsi.*', 'data_pohon.localname', 'data_pohon.foto_pohon']);
    return response()->json($rows);
  }


  // Buat akun login mitra (role Mitra + mitra_id) dari admin — mitra tidak
  // perlu tahu ID member; admin bagikan email+password ke mitra.
  public function buatakunmitra(Request $request){
    $mitraId = (int) $request->input('mitra_id');
    $mitra = Mitra::find($mitraId);
    if (!$mitra) return response()->json(['value'=>'404','pesan'=>'Mitra tidak ditemukan'], 404);

    $name = trim((string)$request->input('name'));
    $emaile = trim((string)$request->input('emaile'));
    $hp = trim((string)$request->input('hp'));
    $passe = (string)$request->input('passe');
    if ($name === '' || $emaile === '' || $passe === '') {
      return response()->json(['value'=>'400','pesan'=>'Nama, email, dan password wajib diisi'], 400);
    }
    if (!filter_var($emaile, FILTER_VALIDATE_EMAIL)) {
      return response()->json(['value'=>'400','pesan'=>'Format email tidak valid'], 400);
    }
    if (strlen($passe) < 6) {
      return response()->json(['value'=>'400','pesan'=>'Password minimal 6 karakter'], 400);
    }
    if (Member::where('emaile', $emaile)->exists()) {
      return response()->json(['value'=>'409','pesan'=>'Email sudah terdaftar'], 409);
    }

    $roleMitra = Role::where('nama', 'Mitra')->first();
    if (!$roleMitra) {
      return response()->json(['value'=>'500','pesan'=>'Role Mitra belum ada — buat di Kelola Role'], 500);
    }

    $m = new Member();
    $m->tanggal = date('Y-m-d');
    $m->name = $name;
    $m->emaile = $emaile;
    $m->hp = $hp;
    $m->passe = md5(sha1($passe));
    $m->count = 0;
    $m->admin = 0;
    $m->confirmed = 'yes';
    $m->tampil = 'yes';
    $m->status = 'Member';
    $m->mati = 0;
    $m->coba = 0;
    $m->kode = '';
    $m->foto = '';
    $m->tentang = '';
    $m->job = '';
    $m->id_token = '';
    $m->idrole = $roleMitra->id;
    $m->mitra_id = $mitraId;
    $m->save();

    return response()->json(['value'=>'200','pesan'=>'Akun mitra dibuat','id'=>$m->id,'email'=>$emaile]);
  }


  // Daftar provinsi unik (dari data organisasi mitra yang dikelola admin)
  // untuk dropdown input provinsi pada program mitra.
  // ===== Provinsi =====
  // Daftar provinsi (id + nama, order by name) — halaman admin Kelola Provinsi.
  public function provinsiadm(){
    $rows = \App\Models\Provinsi::orderBy('name')->get(['id','name']);
    return response()->json($rows);
  }

  public function tambahprovinsi(Request $request){
    $name = trim((string)$request->input('name'));
    if ($name === '') return response()->json(['value'=>400,'pesan'=>'Nama provinsi wajib diisi.']);
    if (\App\Models\Provinsi::whereRaw("LOWER(name) = LOWER(?)", [$name])->exists()) {
      return response()->json(['value'=>409,'pesan'=>'Provinsi "'.$name.'" sudah ada.']);
    }
    $row = \App\Models\Provinsi::create(['name'=>$name]);
    return response()->json(['value'=>200,'id'=>$row->id,'pesan'=>'Berhasil disimpan.']);
  }

  public function editprovinsi(Request $request){
    $id = (int)$request->input('id');
    $row = \App\Models\Provinsi::find($id);
    if (!$row) return response()->json(['value'=>404,'pesan'=>'Provinsi tidak ditemukan.']);
    $name = trim((string)$request->input('name'));
    if ($name === '') return response()->json(['value'=>400,'pesan'=>'Nama provinsi wajib diisi.']);
    if (\App\Models\Provinsi::whereRaw("LOWER(name) = LOWER(?)", [$name])->where('id','!=',$id)->exists()) {
      return response()->json(['value'=>409,'pesan'=>'Provinsi "'.$name.'" sudah ada.']);
    }
    $row->update(['name'=>$name]);
    return response()->json(['value'=>200,'pesan'=>'Berhasil disimpan.']);
  }

  public function hapusprovinsi(Request $request){
    $id = (int)$request->input('id');
    $row = \App\Models\Provinsi::find($id);
    if (!$row) return response()->json(['value'=>404,'pesan'=>'Provinsi tidak ditemukan.']);
    $row->delete();
    return response()->json(['value'=>200,'pesan'=>'Provinsi dihapus.']);
  }

  // Data referensi provinsi — diambil dari tabel `provinsi` baru (sumber tunggal
  // untuk pilihan provinsi di Program Mitra).
  public function provinsilist(Request $request){
    $list = \App\Models\Provinsi::whereNotNull('name')
      ->where('name', '!=', '')
      ->pluck('name')
      ->map(fn ($v) => trim((string) $v))
      ->filter()
      ->unique()
      ->values()
      ->all();
    return response()->json($list);
  }

  // Hitung ulang jumlah_teradopsi dari pohon UNIK yang benar-benar sudah
  // tercatat di data_adopsi untuk pesanan itu. Idempoten — aman dipanggil
  // berulang (input dua kali tidak akan menambah hitungan).
  private function hitungUlangTeradopsi(array $pesananIds): void
  {
    foreach (array_unique($pesananIds) as $pid) {
      $pid = (int) $pid;
      if ($pid <= 0) continue;
      $adopted = (int) DB::table('data_adopsi')
        ->where('pesanan_id', $pid)
        ->distinct()
        ->count('idpohon');
      DB::table('mitra_pesanan')->where('id', $pid)->update(['jumlah_teradopsi' => $adopted]);
    }
  }

  // ===== Program Mitra =====
  public function programmitralist(Request $request){
    $mitraId = (int) $request->input('mitra_id');
    $q = ProgramMitra::orderByDesc('id'); // program terbaru (id terbesar) tampil paling atas
    if ($mitraId > 0) $q->where('mitra_id', $mitraId);
    $rows = $q->get();
    foreach ($rows as $r) {
      $perp = DB::table('perpanjangan_program')->where('program_id', $r->id)->orderByDesc('id')->first();
      $r->perpanjangan_status = $perp ? $perp->status : null;
      // sisa pohon = sum(jumlah - jumlah_teradopsi) dari pesanan program ini
      $sisa = DB::table('mitra_pesanan')
        ->where('program_id', $r->id)
        ->whereIn('status', ['pending', 'approved'])
        ->selectRaw('COALESCE(SUM(IF(jumlah > COALESCE(jumlah_teradopsi,0), jumlah - COALESCE(jumlah_teradopsi,0), 0)),0) AS s')
        ->value('s');
      $r->sisa_pohon = (int) $sisa;
    }
    return response()->json($rows);
  }

  public function tambahprogrammitra(Request $request){
    $mitraId = (int) $request->input('mitra_id');
    $nama = trim((string)$request->input('nama'));
    if ($mitraId <= 0 || $nama === '') {
      return response()->json(['value'=>'400','pesan'=>'Mitra dan nama program wajib diisi'], 400);
    }
    if (!Mitra::find($mitraId)) {
      return response()->json(['value'=>'404','pesan'=>'Mitra tidak ditemukan'], 404);
    }
    $p = new ProgramMitra();
    $p->mitra_id = $mitraId;
    $p->nama = $nama;
    $p->deskripsi = $request->input('deskripsi');
    $p->logo = $request->input('logo');
    $p->tagging_template = $request->input('tagging_template');
    $p->tgl_mulai = $request->input('tgl_mulai') ?: null;
    $p->tgl_selesai = $request->input('tgl_selesai') ?: null;
    $p->durasi = $request->input('durasi') ?: null;
    $p->aktif = (int) $request->input('aktif', 1);
    $p->budget = $request->input('budget') ? (float) $request->input('budget') : null;
    $p->budget_detail = $request->input('budget_detail') ?: null;
    $p->provinsi = $request->input('provinsi') ?: null;
    $p->save();

    // Notifikasi ke admin saat program dibuat mitra via portal (bukan admin).
    if ($request->filled('idmember')) {
      $idMember = (int) $request->input('idmember');
      $member = Member::find($idMember);
      $mitra = Mitra::find($mitraId);
      $namaMitra = $mitra ? (string)$mitra->nama : (string)($member->name ?? 'Mitra');
      $isi = 'Program baru dari ' . $namaMitra . ': ' . $nama . ' — menunggu ditinjau admin.';
      foreach (Member::where('admin', 1)->get() as $admin) {
        $pesan = new Pesan();
        $pesan->idmember = $admin->id;
        $pesan->pesan = $isi;
        $pesan->pesan_en = 'New program from ' . $namaMitra . ': ' . $nama;
        $pesan->link = '/admin/program-mitra';
        $pesan->status = 'noread';
        $pesan->save();
      }
    }
    return response()->json(['value'=>'200','pesan'=>'Program ditambahkan','id'=>$p->id]);
  }

  public function editprogrammitra(Request $request){
    $id = (int) $request->input('id');
    $p = ProgramMitra::find($id);
    if (!$p) return response()->json(['value'=>'404','pesan'=>'Program tidak ditemukan'], 404);
    if ($request->filled('nama')) $p->nama = trim((string)$request->input('nama'));
    if ($request->has('deskripsi')) $p->deskripsi = $request->input('deskripsi');
    if ($request->has('logo')) $p->logo = $request->input('logo');
    if ($request->has('tagging_template')) $p->tagging_template = $request->input('tagging_template');
    if ($request->has('tgl_mulai')) $p->tgl_mulai = $request->input('tgl_mulai') ?: null;
    if ($request->has('tgl_selesai')) $p->tgl_selesai = $request->input('tgl_selesai') ?: null;
    if ($request->has('durasi')) $p->durasi = $request->input('durasi') ?: null;
    if ($request->has('aktif')) $p->aktif = (int)$request->input('aktif');
    if ($request->has('budget')) $p->budget = $request->input('budget') ? (float)$request->input('budget') : null;
    if ($request->has('budget_detail')) $p->budget_detail = $request->input('budget_detail') ?: null;
    if ($request->has('provinsi')) $p->provinsi = $request->input('provinsi') ?: null;
    $p->save();
    return response()->json(['value'=>'200','pesan'=>'Program diperbarui']);
  }

  public function hapusprogrammitra(Request $request){
    $id = (int) $request->input('id');
    $p = ProgramMitra::find($id);
    if (!$p) return response()->json(['value'=>'404','pesan'=>'Program tidak ditemukan'], 404);
    if (\App\Models\Dataadopsi::where('program_id', $id)->exists() || DB::table('mitra_hold_request')->where('program_id', $id)->whereIn('status', ['pending', 'approved'])->exists()) {
      // Hanya request yang masih berjalan (pending/approved) yang menghalangi.
      // Request selesai (cancelled/rejected/dihapus) tetap disimpan sebagai
      // riwayat; pemakaian program_id-nya memakai leftJoin/find() yang aman.
      return response()->json(['value'=>'409','pesan'=>'Program masih memiliki adopsi atau request pohon yang aktif'], 409);
    }
    $p->delete();
    return response()->json(['value'=>'200','pesan'=>'Program dihapus']);
  }


  // Registrasi mandiri mitra (aktif=0, menunggu approval admin).
  public function daftarmitra(Request $request){
    $nama = trim((string) $request->input('nama'));
    $email = trim((string) $request->input('email'));
    $hp = trim((string) $request->input('hp'));
    $alamat = trim((string) $request->input('alamat'));
    $namaPj = trim((string) $request->input('nama_pj'));
    $passe = (string) $request->input('passe');
    if ($nama === '' || $email === '' || $passe === '') {
      return response()->json(['value'=>'400','pesan'=>'Nama lembaga, email, dan password wajib diisi'], 400);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
      return response()->json(['value'=>'400','pesan'=>'Format email tidak valid'], 400);
    }
    if (strlen($passe) < 6) {
      return response()->json(['value'=>'400','pesan'=>'Password minimal 6 karakter'], 400);
    }
    if (Member::where('emaile', $email)->exists()) {
      return response()->json(['value'=>'409','pesan'=>'Email sudah terdaftar'], 409);
    }
    $slug = trim((string) $request->input('slug'));
    if ($slug === '') $slug = \Illuminate\Support\Str::slug($nama);
    if (Mitra::where('slug', $slug)->exists()) {
      $slug = $slug . '-' . time();
    }

    $roleMitra = Role::where('nama', 'Mitra')->first();
    if (!$roleMitra) {
      return response()->json(['value'=>'500','pesan'=>'Role Mitra belum ada'], 500);
    }

    DB::beginTransaction();
    try {
      $mitra = new Mitra();
      $mitra->nama = $nama;
      $mitra->slug = $slug;
      $mitra->logo = $request->input('logo');
      $mitra->alamat = $alamat !== '' ? $alamat : null;
      $mitra->nama_pj = $namaPj !== '' ? $namaPj : null;
      $mitra->email = $email;
      $mitra->hp = $hp !== '' ? $hp : null;
      $mitra->tagging_template = null;
      $mitra->aktif = 0; // menunggu approval admin
      $mitra->save();

      $m = new Member();
      $m->tanggal = date('Y-m-d');
      $m->name = $namaPj !== '' ? $namaPj : $nama;
      $m->emaile = $email;
      $m->hp = $hp;
      $m->passe = md5(sha1($passe));
      $m->count = 0;
      $m->admin = 0;
      $m->confirmed = 'yes';
      $m->tampil = 'yes';
      $m->status = 'Member';
      $m->mati = 0;
      $m->coba = 0;
      $m->kode = '';
      $m->foto = '';
      $m->tentang = '';
      $m->job = '';
      $m->id_token = '';
      $m->idrole = $roleMitra->id;
      $m->mitra_id = $mitra->id;
      $m->save();

      DB::commit();
    } catch (\Throwable $e) {
      DB::rollBack();
      Log::error('daftarmitra gagal: '.$e->getMessage());
      return response()->json(['value'=>'500','pesan'=>'Gagal registrasi: '.$e->getMessage()], 500);
    }

    return response()->json(['value'=>'200','pesan'=>'Registrasi mitra berhasil, menunggu aktivasi admin.','id'=>$mitra->id,'email'=>$email]);
  }


  // ===== Pesanan Pohon Mitra (lokasi + jumlah, menunggu approval admin) =====
  public function mitrarequesorder(Request $request){
    $idMember = (int) $request->input('idmember');
    $m = Member::find($idMember);
    if (!$m || !(int)($m->mitra_id ?? 0)) {
      return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
    }
    $mitraId = (int) $m->mitra_id;
    $desa = trim((string)$request->input('desa'));
    $programId = $request->input('program_id') ? (int)$request->input('program_id') : null;
    $catatan = trim((string)$request->input('catatan'));
    $pilihanRaw = trim((string)$request->input('pohon_pilihan'));

    // Jika mitra memilih pohon tertentu: validasi semua pohon tersedia & pakai jumlahnya otomatis.
    $pilihan = [];
    if ($pilihanRaw !== '') {
      $codes = array_values(array_unique(array_filter(array_map(function ($c) {
        return strtoupper(trim($c));
      }, explode(',', $pilihanRaw)), function ($c) { return $c !== ''; })));
      if (count($codes) > 0 && count($codes) <= 500) {
        $available = Pohon::whereIn('idpohon', $codes)
          ->where('adopted', 'available')
          ->where('beku', '!=', 'yes')
          ->where('reserved_admin', 0)
          ->whereNull('mitra_id')
          ->pluck('idpohon')
          ->map(function ($v) { return strtoupper((string)$v); })
          ->all();
        foreach ($codes as $c) {
          if (in_array($c, $available, true)) $pilihan[] = $c;
        }
        if (count($pilihan) === 0) {
          return response()->json(['value'=>'409','pesan'=>'Pohon yang dipilih sudah tidak tersedia. Muat ulang daftar dan pilih lagi.'], 409);
        }
      }
    }

    if (count($pilihan) > 0) {
      $jumlah = count($pilihan);
    } else {
      $jumlah = (int) $request->input('jumlah');
      if ($jumlah < 1 || $jumlah > 500) {
        return response()->json(['value'=>'400','pesan'=>'Jumlah pohon harus 1-500'], 400);
      }
    }

    DB::beginTransaction();
    try {
      DB::table('mitra_pesanan')->insert([
        'mitra_id' => $mitraId,
        'idmember' => $idMember,
        'program_id' => $programId,
        'desa' => $desa !== '' ? $desa : null,
        'pohon_pilihan' => count($pilihan) > 0 ? json_encode($pilihan) : null,
        'jumlah' => $jumlah,
        'catatan' => $catatan !== '' ? $catatan : null,
        'status' => 'pending',
        'created_at' => now(),
        'updated_at' => now(),
      ]);
      $id = (int) DB::getPdo()->lastInsertId();
      DB::commit();
      return response()->json(['value'=>'200','id'=>$id,'pesan'=>'Permintaan pemesanan terkirim, menunggu approval admin.']);
    } catch (\Throwable $e) {
      DB::rollBack();
      return response()->json(['value'=>'500','pesan'=>'Gagal mengirim pesanan: '.$e->getMessage()], 500);
    }
  }

  public function mitramypesanan(Request $request){
    $idMember = (int) $request->input('idmember');
    $m = Member::find($idMember);
    if (!$m || !(int)($m->mitra_id ?? 0)) {
      return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
    }
    $rows = DB::table('mitra_pesanan as p')
      ->leftJoin('program_mitra as pm', 'pm.id', '=', 'p.program_id')
      ->where('p.mitra_id', $m->mitra_id)
      ->select('p.*', 'pm.nama as program_nama')
      ->orderByDesc('p.id')
      ->get();

    // Perkaya setiap pesanan dengan pohon yang dipesan/dialokasikan (untuk popup mitra)
    foreach ($rows as $r) {
      $r->trees = $this->loadPesananTrees($r);
      $r->tree_count = count($r->trees);
    }

    return response()->json($rows);
  }

  public function mitrapendingpesanan(Request $request){
    $q = trim((string)$request->query('q', $request->input('q', '')));
    $status = strtolower(trim((string)$request->query('status', $request->input('status', 'pending'))));
    $page = max(1, (int)$request->query('page', $request->input('page', 1)));
    $perPage = min(50, max(5, (int)$request->query('per_page', $request->input('per_page', 10))));

    $base = DB::table('mitra_pesanan');
    $summary = [
      'pending' => (clone $base)->where('status', 'pending')->count(),
      'approved' => (clone $base)->where('status', 'approved')->count(),
      'rejected' => (clone $base)->where('status', 'rejected')->count(),
    ];
    $summary['all'] = array_sum($summary);

    $query = DB::table('mitra_pesanan as p')
      ->join('mitra as m', 'm.id', '=', 'p.mitra_id')
      ->join('member as u', 'u.id', '=', 'p.idmember')
      ->leftJoin('program_mitra as pm', 'pm.id', '=', 'p.program_id');

    if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
      $query->where('p.status', $status);
    }
    if ($q !== '') {
      $query->where(function ($w) use ($q) {
        $w->where('m.nama', 'like', "%{$q}%")
          ->orWhere('u.name', 'like', "%{$q}%")
          ->orWhere('p.desa', 'like', "%{$q}%")
          ->orWhere('p.catatan', 'like', "%{$q}%")
          ->orWhere('pm.nama', 'like', "%{$q}%");
      });
    }

    $total = (clone $query)->count();
    $rows = $query->select('p.*', 'm.nama as mitra_nama', 'u.name as member_nama', 'pm.nama as program_nama')
      ->orderByDesc('p.id')
      ->forPage($page, $perPage)
      ->get();
    foreach ($rows as $r) {
      $r->trees = $this->loadPesananTrees($r);
      $r->tree_count = count($r->trees);
    }

    return response()->json([
      'data' => $rows,
      'total' => $total,
      'summary' => $summary,
      'page' => $page,
      'per_page' => $perPage,
    ]);
  }

  // Admin: ganti alokasi pohon untuk pesanan yang sudah disetujui.
  public function gantiAlokasiPohon(Request $request){
    $id = (int) $request->input('id');
    $raw = $request->input('kode_pohon');
    $codes = [];
    if (is_string($raw) && trim($raw) !== '') {
      $codes = array_values(array_unique(array_map(fn($v) => strtoupper(trim((string)$v)), explode(',', $raw))));
    } elseif (is_array($raw)) {
      $codes = array_values(array_unique(array_map(fn($v) => strtoupper(trim((string)$v)), $raw)));
    }
    if (!$id || count($codes) === 0) {
      return response()->json(['value'=>'400','pesan'=>'Pilih minimal satu pohon'], 400);
    }
    $req = DB::table('mitra_pesanan')->where('id', $id)->where('status', 'approved')->first();
    if (!$req) return response()->json(['value'=>'404','pesan'=>'Pesanan disetujui tidak ditemukan'], 404);
    $kuota = max(0, (int) $req->jumlah - (int) ($req->jumlah_teradopsi ?? 0));
    if ($kuota <= 0) {
      return response()->json(['value'=>'400','pesan'=>'Semua pohon pesanan ini sudah diadopsi — tidak ada yang bisa dialokasikan ulang'], 400);
    }
    if (count($codes) < 1 || count($codes) > $kuota) {
      return response()->json(['value'=>'400','pesan'=>'Pilih 1 sampai '.$kuota.' pohon (maksimal sisa pesanan)'], 400);
    }

    $program = $req->program_id ? ProgramMitra::find($req->program_id) : null;
    $provinsiList = $program && $program->provinsi
      ? array_values(array_filter(array_map('trim', explode(',', (string) $program->provinsi))))
      : [];
    $sedangDipilih = DB::table('mitra_hold_request')->where('idpesanan', $id)->where('status', 'approved')->pluck('idpohon')->all();
    $query = Pohon::whereIn('idpohon', $codes)
      ->where('beku', '!=', 'yes')
      ->where(function ($w) use ($req, $sedangDipilih) {
        $w->where(function ($a) {
            $a->where('adopted', 'available')->whereNull('mitra_id')->where('reserved_admin', 0);
          });
        if (count($sedangDipilih) > 0) {
          $w->orWhere(function ($b) use ($req, $sedangDipilih) {
            $b->where('adopted', 'reserved')->where('mitra_id', $req->mitra_id)->whereIn('idpohon', $sedangDipilih);
          });
        }
      });
    if (count($provinsiList) > 0) {
      $query->whereIn('desa', Desa::whereIn('provinsi', $provinsiList)->pluck('nama')->all());
    }
    $rows = $query->orderBy('id')->get();
    if ($rows->count() < count($codes)) {
      return response()->json(['value'=>'409','pesan'=>'Sebagian pohon tidak tersedia / di luar provinsi program'], 409);
    }

    $mitra = Mitra::find($req->mitra_id);
    $adminId = (int) $request->input('iduser', 0);
    DB::beginTransaction();
    try {
      $oldHolds = DB::table('mitra_hold_request')->where('idpesanan', $id)->where('status', 'approved')->get();
      foreach ($oldHolds as $h) {
        DB::table('data_pohon')
          ->where('idpohon', $h->idpohon)
          ->where('mitra_id', $req->mitra_id)
          ->where('adopted', 'reserved')
          ->update([
            'adopted' => 'available', 'mitra_id' => null, 'reserved_name' => null,
            'reserved_at' => null, 'reserved_admin' => 0, 'tgl_pesan' => null,
          ]);
      }
      if ($oldHolds->count() > 0) {
        DB::table('mitra_hold_request')->whereIn('id', $oldHolds->pluck('id'))
          ->update(['status' => 'cancelled', 'updated_at' => now()]);
      }
      foreach ($rows as $p) {
        $p->adopted = 'reserved';
        $p->mitra_id = $req->mitra_id;
        $p->reserved_name = $mitra ? $mitra->nama : null;
        $p->reserved_at = now();
        $p->tgl_pesan = date('Y-m-d');
        $p->update();
        DB::table('mitra_hold_request')->insert([
          'mitra_id' => $req->mitra_id,
          'idmember' => $req->idmember,
          'idpesanan' => $req->id,
          'idpohon' => $p->idpohon,
          'program_id' => $req->program_id,
          'status' => 'approved',
          'approved_by' => $adminId,
          'approved_at' => now(),
          'created_at' => now(),
          'updated_at' => now(),
        ]);
      }
      DB::table('mitra_pesanan')->where('id', $id)->update(['updated_at' => now()]);
      DB::commit();
    } catch (\Throwable $e) {
      DB::rollBack();
      return response()->json(['value'=>'500','pesan'=>'Gagal mengganti alokasi pohon'], 500);
    }
    return response()->json(['value'=>'200','pesan'=>count($rows).' pohon dialokasikan ulang']);
  }

  // Admin: daftar pohon tersedia di provinsi program (dipilih saat alokasi).
  public function pohonTersediaAdmin(Request $request){
    $k = env('ADMIN_API_KEY','');
    if ($k === '' || !hash_equals($k, (string) $request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $programId = (int) $request->input('program_id');
    $desa = trim((string) $request->input('desa'));
    $pesananId = (int) $request->input('pesanan_id');
    $program = $programId ? ProgramMitra::find($programId) : null;
    $provinsiList = $program && $program->provinsi
      ? array_values(array_filter(array_map('trim', explode(',', (string) $program->provinsi))))
      : [];
    // Pohon tersedia + pohon yang sedang dialokasikan ke pesanan ini (supaya
    // admin bisa mempertahankan pilihan lama saat mengatur ulang).
    $sedangDipilih = $pesananId > 0
      ? DB::table('mitra_hold_request')->where('idpesanan', $pesananId)->where('status', 'approved')->pluck('idpohon')->all()
      : [];
    $query = Pohon::where('beku', '!=', 'yes')
      ->where(function ($w) use ($sedangDipilih) {
        $w->where(function ($a) {
            $a->where('adopted', 'available')->whereNull('mitra_id')->where('reserved_admin', 0);
          });
        if (count($sedangDipilih) > 0) {
          $w->orWhere(function ($b) use ($sedangDipilih) {
            $b->where('adopted', 'reserved')->whereIn('idpohon', $sedangDipilih);
          });
        }
      });
    if ($desa !== '') $query->where('desa', $desa);
    if (count($provinsiList) > 0) {
      $query->whereIn('desa', Desa::whereIn('provinsi', $provinsiList)->pluck('nama')->all());
    }
    $rows = $query->orderBy('id')->limit(300)->get();
    foreach ($rows as $r) {
      $r->sedang_dipilih = in_array($r->idpohon, $sedangDipilih, true);
    }
    return response()->json(['data'=>$rows, 'provinsi'=>$provinsiList]);
  }

  // Admin approve → alokasi N pohon tersedia (dari desa yang diminta atau semua) ke mitra.
  public function mitraapprovepesanan(Request $request){
    $reqId = (int) $request->input('id');
    $adminId = (int) $request->input('iduser', 0);
    $req = DB::table('mitra_pesanan')->where('id', $reqId)->where('status', 'pending')->first();
    if (!$req) {
      return response()->json(['value'=>'404','pesan'=>'Pesanan tidak ditemukan / sudah diproses'], 404);
    }
    $mitra = Mitra::find($req->mitra_id);
    if (!$mitra) {
      return response()->json(['value'=>'404','pesan'=>'Mitra tidak ditemukan'], 404);
    }

    // Batasi alokasi ke provinsi yang diminta mitra pada program (bisa lebih dari satu).
    $program = $req->program_id ? ProgramMitra::find($req->program_id) : null;
    $provinsiList = $program && $program->provinsi
      ? array_values(array_filter(array_map('trim', explode(',', (string) $program->provinsi))))
      : [];
    $desaDiProvinsi = count($provinsiList) > 0
      ? Desa::whereIn('provinsi', $provinsiList)->pluck('nama')->all()
      : [];

    // Kode pohon yang dipilih admin saat "Setujui & Alokasikan" (comma separated).
    $pilihanAdminRaw = $request->input('pohon_pilihan_admin');
    $kodeAdmin = [];
    if (is_string($pilihanAdminRaw) && trim($pilihanAdminRaw) !== '') {
      $kodeAdmin = array_values(array_unique(array_map(fn($v) => strtoupper(trim((string)$v)), explode(',', $pilihanAdminRaw))));
    } elseif (is_array($pilihanAdminRaw)) {
      $kodeAdmin = array_values(array_unique(array_map(fn($v) => strtoupper(trim((string)$v)), $pilihanAdminRaw)));
    }

    // Pohon pilihan dari mitra → alokasikan persis pohon tersebut (cek ulang saat approve).
    $pilihan = !empty($req->pohon_pilihan) ? json_decode((string)$req->pohon_pilihan, true) : [];
    if (!is_array($pilihan)) $pilihan = [];

    if (count($kodeAdmin) > 0) {
      // Admin memilih langsung pohon dari daftar provinsi program.
      $rows = Pohon::whereIn('idpohon', $kodeAdmin)
        ->where('adopted', 'available')
        ->where('beku', '!=', 'yes')
        ->whereNull('mitra_id')
        ->where('reserved_admin', 0)
        ->when(count($desaDiProvinsi) > 0, fn($q) => $q->whereIn('desa', $desaDiProvinsi))
        ->orderBy('id')
        ->get()
        ->take((int) $req->jumlah);
      if ($rows->count() < count($kodeAdmin)) {
        return response()->json(
          ['value'=>'409','pesan'=>'Sebagian pohon pilihan tidak tersedia / di luar provinsi program (pilih ' . count($kodeAdmin) . ', cocok ' . $rows->count() . ')'],
          409,
        );
      }
      if (count($kodeAdmin) > (int) $req->jumlah) {
        return response()->json(['value'=>'400','pesan'=>'Jumlah pohon pilihan melebihi kuota pesanan'], 400);
      }
      $dilewati = 0;
      $allocatedLabel = 'pohon pilihan admin disetujui';
    } elseif (count($pilihan) > 0) {
      $codes = array_values(array_unique(array_map(function ($v) {
        return strtoupper(trim((string)$v));
      }, $pilihan)));
      $rows = Pohon::whereIn('idpohon', $codes)
        ->where('adopted', 'available')
        ->where('beku', '!=', 'yes')
        ->whereNull('mitra_id')
        ->where('reserved_admin', 0)
        ->orderBy('id')
        ->get();
      $dilewati = count($codes) - $rows->count();
      if ($rows->isEmpty()) {
        return response()->json(['value'=>'409','pesan'=>'Pohon yang dipilih sudah tidak tersedia (mungkin diambil mitra lain / publik).'], 409);
      }
      $allocatedLabel = 'pohon pilihan disetujui';
    } else {
      // cari pohon tersedia di desa diminta DAN di provinsi program
      $query = Pohon::where('adopted', 'available')
        ->where('beku', '!=', 'yes')
        ->whereNull('mitra_id')
        ->where('reserved_admin', 0);
      if ($req->desa) {
        $query->where('desa', $req->desa);
      }
      if (count($desaDiProvinsi) > 0) {
        $query->whereIn('desa', $desaDiProvinsi);
      }
      $rows = $query->orderBy('id')->limit((int)$req->jumlah)->get();
      if ($rows->count() < (int)$req->jumlah) {
        $infoProvinsi = count($provinsiList) > 0 ? ' di provinsi ' . implode(', ', $provinsiList) : '';
        return response()->json(
          ['value'=>'409','pesan'=>'Pohon tersedia tidak cukup'.$infoProvinsi.' (diminta '.$req->jumlah.', tersedia '.$rows->count().')'],
          409,
        );
      }
      $dilewati = 0;
      $allocatedLabel = 'pohon dialokasikan';
    }

    // Total harga pohon yang dialokasikan tidak boleh melebihi budget program.
    $prog = $req->program_id ? ProgramMitra::find($req->program_id) : null;
    if ($prog && (float)($prog->budget ?? 0) > 0) {
      $totalPilihan = (float) $rows->sum('harga');
      if ($totalPilihan > (float) $prog->budget) {
        return response()->json(
          ['value'=>'400','pesan'=>'Total harga pohon (' . number_format($totalPilihan, 0, ',', '.') . ') melebihi budget program (' . number_format((float)$prog->budget, 0, ',', '.') . ')'],
          400,
        );
      }
    }

    DB::beginTransaction();
    try {
      foreach ($rows as $p) {
        $p->adopted = 'reserved';
        $p->mitra_id = $req->mitra_id;
        $p->reserved_name = $mitra->nama;
        $p->reserved_at = now();
        $p->tgl_pesan = date('Y-m-d');
        $p->update();

        DB::table('mitra_hold_request')->insert([
          'mitra_id' => $req->mitra_id,
          'idmember' => $req->idmember,
          'idpesanan' => $req->id,
          'idpohon' => $p->idpohon,
          'program_id' => $req->program_id,
          'status' => 'approved',
          'approved_by' => $adminId,
          'approved_at' => now(),
          'created_at' => now(),
          'updated_at' => now(),
        ]);
      }
      DB::table('mitra_pesanan')->where('id', $reqId)->update([
        'status' => 'approved',
        'approved_by' => $adminId,
        'approved_at' => now(),
        'updated_at' => now(),
      ]);
      try {
        $pesan = new Pesan();
        $pesan->idmember = $req->idmember;
        $skippedNote = $dilewati > 0 ? " ({$dilewati} pohon pilihan sudah tidak tersedia)" : '';
        $pesan->pesan = "Pesanan Anda disetujui: {$rows->count()} pohon dialokasikan{$skippedNote}.";
        $pesan->pesan_en = "Your order has been approved: {$rows->count()} trees allocated.";
        $pesan->link = '/mitra/pesanan';
        $pesan->status = 'noread';
        $pesan->save();
        $this->kirimPush($req->idmember, 'Pesanan Disetujui', "{$rows->count()} pohon dialokasikan untuk Anda.");
      } catch (\Throwable $e) {
        Log::error('notifikasi mitraapprovepesanan gagal: '.$e->getMessage());
      }
      DB::commit();
      return response()->json(['value'=>'200','pesan'=>$rows->count().' pohon dialokasikan untuk '.$mitra->nama.($dilewati > 0 ? " ({$dilewati} pilihan jadi tidak tersedia)" : ''),'jumlah'=>$rows->count(),'dilewati'=>$dilewati]);
    } catch (\Throwable $e) {
      DB::rollBack();
      return response()->json(['value'=>'500','pesan'=>'Gagal alokasi: '.$e->getMessage()], 500);
    }
  }

  public function mitrarejectpesanan(Request $request){
    $reqId = (int) $request->input('id');
    $row = DB::table('mitra_pesanan')->where('id', $reqId)->where('status', 'pending')->first();
    if (!$row) {
      return response()->json(['value'=>'404','pesan'=>'Pesanan tidak ditemukan / sudah diproses'], 404);
    }
    DB::table('mitra_pesanan')->where('id', $reqId)->update(['status'=>'rejected','updated_at'=>now()]);
    try {
      $pesan = new Pesan();
      $pesan->idmember = $row->idmember;
      $pesan->pesan = "Pesanan Anda ditolak. Silakan hubungi admin untuk keterangan lebih lanjut.";
      $pesan->pesan_en = "Your order has been rejected. Please contact admin for details.";
      $pesan->link = '/mitra/pesanan';
      $pesan->status = 'noread';
      $pesan->save();
      $this->kirimPush($row->idmember, 'Pesanan Ditolak', 'Pesanan pohon Anda ditolak.');
    } catch (\Throwable $e) {
      Log::error('notifikasi mitrarejectpesanan gagal: '.$e->getMessage());
    }
    return response()->json(['value'=>'200','pesan'=>'Pesanan ditolak']);
  }


  // Mitra mengatur template tagging untuk program miliknya (own program only).
  public function settaggingprogrammitra(Request $request){
    $idMember = (int) $request->input('idmember');
    $m = Member::find($idMember);
    if (!$m || !(int)($m->mitra_id ?? 0)) {
      return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
    }
    $mitraId = (int) $m->mitra_id;

    $programId = (int) $request->input('program_id');
    $tagging = trim((string)$request->input('tagging_template'));
    $program = ProgramMitra::where('id', $programId)->where('mitra_id', $mitraId)->first();
    if (!$program) {
      return response()->json(['value'=>'404','pesan'=>'Program tidak ditemukan atau bukan milik Anda'], 404);
    }
    $program->tagging_template = $tagging !== '' ? $tagging : null;
    $program->save();
    return response()->json(['value'=>'200','pesan'=>'Desain tagging disimpan','tagging_template'=>$program->tagging_template]);
  }


  // Mitra edit profil lembaga sendiri (bukan nama lembaga & slug — tetap).
  public function editmitraprofil(Request $request){
    $idMember = (int) $request->input('idmember');
    $m = Member::find($idMember);
    if (!$m || !(int)($m->mitra_id ?? 0)) {
      return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
    }
    $mitra = Mitra::find($m->mitra_id);
    if (!$mitra) {
      return response()->json(['value'=>'404','pesan'=>'Mitra tidak ditemukan'], 404);
    }
    $mitra->alamat = $request->input('alamat', $mitra->alamat);
    $mitra->nama_pj = $request->input('nama_pj', $mitra->nama_pj);
    $mitra->email = $request->input('email', $mitra->email);
    $mitra->hp = $request->input('hp', $mitra->hp);
    if ($request->filled('logo')) $mitra->logo = $request->input('logo');
    $mitra->save();

    // update juga profil member (nama_pJ/kontak)
    $m->name = trim((string)$request->input('nama_pj', $m->name)) ?: $m->name;
    $m->hp = $request->input('hp', $m->hp);
    $m->save();

    return response()->json(['value'=>'200','pesan'=>'Profil lembaga diperbarui']);
  }

  // Ganti password member mitra (wajib tahu password lama).
  public function gantipasswordmitra(Request $request){
    $idMember = (int) $request->input('idmember');
    $passwordLama = (string) $request->input('password_lama');
    $passwordBaru = (string) $request->input('password_baru');
    if ($passwordLama === '' || $passwordBaru === '') {
      return response()->json(['value'=>'400','pesan'=>'Password lama & baru wajib diisi'], 400);
    }
    if (strlen($passwordBaru) < 6) {
      return response()->json(['value'=>'400','pesan'=>'Password baru minimal 6 karakter'], 400);
    }
    $m = Member::find($idMember);
    if (!$m) {
      return response()->json(['value'=>'404','pesan'=>'Member tidak ditemukan'], 404);
    }
    if (md5(sha1($passwordLama)) !== $m->passe) {
      return response()->json(['value'=>'403','pesan'=>'Password lama salah'], 403);
    }
    $m->passe = md5(sha1($passwordBaru));
    $m->save();
    return response()->json(['value'=>'200','pesan'=>'Password berhasil diubah']);
  }


  // Simpan jawaban "dari mana Anda tahu Pohon Asuh?" dari pengguna (token-based).
  public function simpansumberinfo(Request $request){
    $token = (string)$request->input('token');
    $sumber = trim((string)$request->input('sumber_info'));
    if ($token === '' || $sumber === '') {
      return response()->json(['value'=>'400','pesan'=>'token dan sumber_info wajib diisi'], 400);
    }
    $row = DB::table('email_tokens')
      ->where('jenis', 'sumber')
      ->where('token_hash', hash('sha256', $token))
      ->where('created_at', '>', now()->subHours(2))
      ->first();
    if (!$row) {
      return response()->json(['value'=>'403','pesan'=>'Token tidak dikenal atau kedaluwarsa'], 403);
    }
    $member = Member::where('emaile', $row->email)->first();
    if (!$member) {
      return response()->json(['value'=>'404','pesan'=>'Member tidak ditemukan'], 404);
    }
    $member->sumber_info = mb_substr($sumber, 0, 80);
    $member->save();
    DB::table('email_tokens')->where('id', $row->id)->delete();
    return response()->json(['value'=>'1','pesan'=>'Terima kasih atas jawabannya!']);
  }

  // Admin: daftar sumber info pengguna (untuk dashboard admin).
  public function sumberinfoadmn(Request $request){
    $k = env('ADMIN_API_KEY', '');
    if ($k === '' || !hash_equals($k, (string) $request->header('X-Admin-Key', ''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $q = trim((string)$request->input('q', ''));
    $perPage = min(500, max(1, (int)$request->input('per_page', 50)));
    $query = Member::whereNotNull('sumber_info')
      ->selectRaw("id, name, emaile, hp, sumber_info, tanggal, created_at");
    if ($q !== '') {
      $query->where(function ($w) use ($q) {
        $w->where('name', 'like', "%{$q}%")
          ->orWhere('emaile', 'like', "%{$q}%")
          ->orWhere('sumber_info', 'like', "%{$q}%");
      });
    }
    $total = (clone $query)->count();
    $rows = $query->orderByDesc('created_at')->forPage((int)$request->input('page', 1), $perPage)->get();

    $summary = [];
    $sumsi = Member::whereNotNull('sumber_info')->selectRaw('sumber_info, COUNT(*) as jml')->groupBy('sumber_info')->get();
    foreach ($sumsi as $s) {
      $summary[$s->sumber_info] = (int)$s->jml;
    }

    return response()->json([
      'data' => $rows,
      'total' => $total,
      'summary' => $summary,
    ]);
  }


  // ===== Organisasi Mitra: pendaftaran multi-langkah =====
  // Validasi lengkap sesuai RESTful: field, panjang, format, unik.
  public function daftarmgregistration(Request $request){
    $errors = [];

    $nama = mb_substr(trim((string)$request->input('nama')), 0, 150);
  $alamat = mb_substr(trim((string)$request->input('alamat')), 0, 255);
  $namaPj = mb_substr(trim((string)$request->input('nama_pj')), 0, 150);
  $jabatan = mb_substr(trim((string)$request->input('jabatan')), 0, 100);
  $emailPj = mb_substr(strtolower(trim((string)$request->input('email_pj'))), 0, 150);
  $hpPj = mb_substr(trim((string)$request->input('hp_pj')), 0, 50);
  $emailLogin = mb_substr(strtolower(trim((string)$request->input('email'))), 0, 150);
  $username = mb_substr(strtolower(trim((string)$request->input('username'))), 0, 30);
  $password = (string)$request->input('password');
  $jenis = strtolower(trim((string)$request->input('jenis')));
  $bidang = trim((string)$request->input('bidang_kegiatan'));
  $bidangLain = trim((string)$request->input('bidang_kegiatan_lain'));
  $provinsi = mb_substr(trim((string)$request->input('provinsi')), 0, 150);
  $kota = mb_substr(trim((string)$request->input('kota')), 0, 150);
  $website = mb_substr(trim((string)$request->input('website')), 0, 255);
  $deskripsi = trim((string)$request->input('deskripsi'));

  if ($nama === '' || mb_strlen($nama) < 3) $errors[] = 'Nama organisasi minimal 3 karakter.';
  if ($nama !== '' && mb_strlen($nama) > 150) $errors[] = 'Nama organisasi maksimal 150 karakter.';

  $jenisOptions = ['perusahaan','ngo','komunitas','yayasan','pendidikan','pemerintah','lainnya'];
  if ($jenis === '' || !in_array($jenis, $jenisOptions, true)) $errors[] = 'Jenis organisasi wajib dipilih.';

  if ($provinsi === '') $errors[] = 'Provinsi wajib diisi.';
  if ($kota === '') $errors[] = 'Kota/Kabupaten wajib diisi.';

  if ($alamat === '') $errors[] = 'Alamat wajib diisi.';
  if ($alamat !== '' && mb_strlen($alamat) > 255) $errors[] = 'Alamat maksimal 255 karakter.';

  $bidangOptions = ['Lingkungan dan Konservasi','Pendidikan','Sosial dan Pemberdayaan','CSR','Keanekaragaman Hayati','Perubahan Iklim','Lainnya'];
  if ($bidang === '' || !in_array($bidang, $bidangOptions, true)) $errors[] = 'Bidang kegiatan wajib dipilih.';
  if ($bidang === 'Lainnya') {
    if ($bidangLain === '') $errors[] = 'Bidang Kegiatan dipilih “Lainnya” — silakan isi detail kegiatan wajib diisi.';
    else if (mb_strlen($bidangLain) > 150) $errors[] = 'Detail bidang kegiatan lainnya maksimal 150 karakter.';
  }

  if ($website !== '' && !filter_var($website, FILTER_VALIDATE_URL)) $errors[] = 'Format website tidak valid.';
  if ($website !== '' && mb_strlen($website) > 255) $errors[] = 'Website maksimal 255 karakter.';

  if ($deskripsi === '' || mb_strlen($deskripsi) < 10) $errors[] = 'Deskripsi organisasi minimal 10 karakter.';

  if ($namaPj === '' || mb_strlen($namaPj) < 3) $errors[] = 'Nama penanggung jawab wajib diisi.';
  if ($jabatan === '') $errors[] = 'Jabatan penanggung jawab wajib diisi.';

  if ($emailPj === '' || !filter_var($emailPj, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email penanggung jawab tidak valid.';

  $hpNormalized = preg_replace('/[\s\-()]/', '', $hpPj);
  if ($hpNormalized === '' || !preg_match('/^\+?[0-9]{9,20}$/', $hpNormalized)) $errors[] = 'Nomor WhatsApp tidak valid (9–20 digit).';

  if ($emailLogin === '' || !filter_var($emailLogin, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email login tidak valid.';
  if ($username === '' || !preg_match('/^[a-z0-9_.]{3,30}$/', $username)) $errors[] = 'Nama pengguna 3–30 karakter: huruf kecil/angka/titik/underscore.';

  if ($password === '' || strlen($password) < 8) $errors[] = 'Kata sandi minimal 8 karakter.';

  if (count($errors) > 0) {
    return response()->json(['value'=>'400','pesan'=>implode("\n", $errors)], 400);
  }

  if (Member::where('emaile', $emailLogin)->exists()) {
    $errors[] = 'Email login sudah terdaftar.';
  }
  // cek email_pj terpakai oleh organisasi lain agar tidak duplikat
  if (OrganisasiMitra::where('email_pj', $emailPj)->exists()) {
    $errors[] = 'Email penanggung jawab sudah terpakai oleh organisasi lain.';
  }
  if (count($errors) > 0) {
    return response()->json(['value'=>'409','pesan'=>implode("\n", $errors)], 409);
  }
    $logo = null;
    if ($request->hasFile('logo')) {
      $f = $request->file('logo');
      $ext = strtolower($f->getClientOriginalExtension());
      if (!in_array($ext, ['jpg','jpeg','png','webp'], true)) {
        return response()->json(['value'=>'400','pesan'=>'Logo harus jpg/png/webp'], 400);
      }
      if ($f->getSize() > 5000000) {
        return response()->json(['value'=>'400','pesan'=>'Logo maksimal 5 MB'], 400);
      }
      $dest = base_path('public/assets');
      if (!is_dir($dest)) mkdir($dest, 0775, true);
      $name = 'org_' . time() . '_' . substr(md5($f->getClientOriginalName() . microtime()), 0, 6) . '.' . $ext;
      $f->move($dest, $name);
      $logo = $name;
    }

    // Dokumen pendukung: profil_org, dokumen_legal, surat_penunjukan (diupload sebagai file)
    $docFiles = ['profil_org' => null, 'dokumen_legal' => null, 'surat_penunjukan' => null];
    $docLabels = ['profil_org' => 'Profil organisasi', 'dokumen_legal' => 'Dokumen legalitas', 'surat_penunjukan' => 'Surat penunjukan'];
    foreach ($docLabels as $field => $label) {
      if (!$request->hasFile($field)) continue;
      $f = $request->file($field);
      $ext = strtolower($f->getClientOriginalExtension());
      $exts = $field === 'profil_org' ? ['pdf'] : ['pdf','jpg','jpeg','png','webp'];
      if (!in_array($ext, $exts, true)) {
        return response()->json(['value'=>'400','pesan'=>$label.' harus berformat '.strtoupper(implode('/', $exts))], 400);
      }
      if ($f->getSize() > 5000000) {
        return response()->json(['value'=>'400','pesan'=>$label.' maksimal 5 MB'], 400);
      }
      $dest = base_path('public/assets');
      if (!is_dir($dest)) mkdir($dest, 0775, true);
      $name = strtolower($field) . '_' . time() . '_' . substr(md5($f->getClientOriginalName() . microtime()), 0, 6) . '.' . $ext;
      $f->move($dest, $name);
      $docFiles[$field] = $name;
    }
    $kategori = [
      'perusahaan' => 'Perusahaan',
      'ngo' => 'NGO/Organisasi Nonprofit',
      'komunitas' => 'Komunitas',
      'yayasan' => 'Yayasan',
      'pendidikan' => 'Lembaga Pendidikan',
      'pemerintah' => 'Instansi Pemerintah',
      'lainnya' => 'Lainnya',
    ];
    $jenis = $kategori[$request->input('jenis')] ?? 'Lainnya';
    $bidangOptions = ['Lingkungan dan Konservasi','Pendidikan','Sosial dan Pemberdayaan','CSR','Keanekaragaman Hayati','Perubahan Iklim','Lainnya'];
    $bidang = trim((string)$request->input('bidang_kegiatan'));
    if (!in_array($bidang, $bidangOptions, true)) $bidang = 'Lainnya';
    $bidangLain = trim((string)$request->input('bidang_kegiatan_lain'));
    if ($bidang === 'Lainnya' && $bidangLain !== '') $bidang = $bidangLain;

    DB::beginTransaction();
    try {
      $roleMito = Role::where('nama', 'Mitra')->first();
      $m = new Member();
      $m->tanggal = date('Y-m-d');
      $m->name = $namaPj;
      $m->emaile = $emailLogin;
      $m->hp = $hpPj;
      $m->passe = md5(sha1($password));
      $m->count = 0;
      $m->admin = 0;
      $m->confirmed = 'yes';
      $m->tampil = 'yes';
      $m->status = 'Member';
      $m->mati = 0;
      $m->coba = 0;
      $m->kode = '';
      $m->foto = '';
      $m->tentang = '';
      $m->job = '';
      $m->id_token = '';
      $m->idrole = $roleMito?->id;
      $m->save();
      $o = new OrganisasiMitra();
      $o->member_id = $m->id;
      $o->nama = $nama;
      $o->slug = Str::slug($nama).'-'.$m->id;
      $o->jenis = $jenis;
      $o->logo = $logo;
      $o->website = $request->input('website');
      $o->negara = $request->input('negara', 'Indonesia');
      $o->provinsi = trim((string)$request->input('provinsi'));
      $o->kota = trim((string)$request->input('kota'));
      $o->alamat = $alamat;
      $o->bidang_kegiatan = $bidang;
      $o->deskripsi = $request->input('deskripsi');
      $o->nama_pj = $namaPj;
      $o->jabatan = $jabatan;
      $o->divisi = $request->input('divisi');
      $o->email_pj = $emailPj;
      $o->hp_pj = $hpPj;
      $o->profil_org = $docFiles['profil_org'];
      $o->dokumen_legal = $docFiles['dokumen_legal'];
      $o->surat_penunjukan = $docFiles['surat_penunjukan'];
      $o->status = 'menunggu_verifikasi';
      $o->save();
      DB::commit();
    } catch (\Throwable $e) {
      DB::rollBack();
      Log::error('daftarmgregistration gagal: '.$e->getMessage());
      return response()->json(['value'=>'500','pesan'=>'Gagal mendaftarkan organisasi'], 500);
    }

    try {
      $html = $this->templateEmail(
        'Pendaftaran Mitra Diterima',
        'Halo '.htmlspecialchars($namaPj, ENT_QUOTES, 'UTF-8').', kami sudah menerima pendaftaran organisasi Anda di Pohon Asuh. Tim admin akan memeriksa dokumen dan informasi yang Anda kirimkan. Kami akan mengirimkan notifikasi ke email berikut setelah pendaftaran Anda disetujui atau bila ada perbaikan yang diperlukan.',
        'Login Pohon Asuh',
        'https://pohonasuh.io/masuk',
        'Apabila bukan Anda yang mendaftar, abaikan email ini. Jangan bagikan informasi akun Anda kepada siapa pun.'
      );
      $this->kirimEmailResend($emailPj, 'Pendaftaran Mitra Diterima — Pohon Asuh', $html);
    } catch (\Throwable $e) {
      Log::error('kirim welcome email gagal: '.$e->getMessage());
    }

    // Token survei "Bagaimana Anda mengetahui tentang Pohon Asuh?" (1x pakai, 2 jam)
    // — dipakai halaman /pendaftaran-berhasil untuk menyimpan member.sumber_info.
    $sumberToken = null;
    try {
      $sumberToken = bin2hex(random_bytes(16));
      DB::table('email_tokens')->insert([
        'email' => $emailLogin,
        'jenis' => 'sumber',
        'token_hash' => hash('sha256', $sumberToken),
        'created_at' => now(),
      ]);
    } catch (\Throwable $e) {
      Log::error('gagal buat sumber token: '.$e->getMessage());
      $sumberToken = null;
    }

    $o = OrganisasiMitra::where('member_id', $m->id)->first();
    return response()->json(['value'=>'201','pesan'=>'Pendaftaran berhasil. Kami telah mengirimkan detail pendaftaran ke email Anda. Admin akan memverifikasi sebelum akun dapat digunakan.','id'=>$o?->id,'email'=>$emailPj,'sumber_token'=>$sumberToken]);
  }

  public function verifikasiotporg(Request $request){
    $idorga = (int)$request->input('idorga');
    $code = trim((string)$request->input('code'));
    if (!$idorga || $code === '') return response()->json(['value'=>'400','pesan'=>'id dan code wajib'], 400);
    $o = OrganisasiMitra::find($idorga);
    if (!$o) return response()->json(['value'=>'404','pesan'=>'Pendaftaran tidak ditemukan'], 404);
    if ($o->otp_sent_at && $o->otp_sent_at < now()->subMinutes(10)) return response()->json(['value'=>'409','pesan'=>'Kode kedaluwarsa. Silakan kirim ulang.'], 409);
    if ((int)$o->otp_attempts >= 5) return response()->json(['value'=>'429','pesan'=>'Terlalu banyak percobaan. Silakan kirim ulang.'], 429);
    if (hash('sha256', $code) !== $o->otp_hash) {
      $o->otp_attempts = (int)$o->otp_attempts + 1;
      $o->save();
      return response()->json(['value'=>'403','pesan'=>'Kode salah.'], 403);
    }
    $o->status = 'menunggu_verifikasi';
    $o->otp_hash = null;
    $o->otp_attempts = 0;
    $o->save();
    return response()->json(['value'=>'200','pesan'=>'OTP dikonfirmasi. Pendaftaran menunggu verifikasi admin.']);
  }

  public function organisasiSetAdmin(Request $request){
    $idorga = (int)$request->input('idorga');
    $aksi = trim((string)$request->input('aksi'));
    $note = mb_substr(trim((string)$request->input('note')), 0, 1000);
    $k = env('ADMIN_API_KEY', '');
    if ($k === '' || !hash_equals($k, (string)$request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    if (!in_array($aksi, ['setujui','perbaikan','tolak'], true)) return response()->json(['value'=>'400','pesan'=>'aksi tidak valid'], 400);
    $o = OrganisasiMitra::find($idorga);
    if (!$o) return response()->json(['value'=>'404','pesan'=>'Organisasi tidak ditemukan'], 404);
    $o->admin_note = $note;
    $o->verified_by = (int)$request->input('iduser', 0);
    $o->verified_at = now();
    if ($aksi === 'setujui') $o->status = 'disetujui';
    elseif ($aksi === 'perbaikan') $o->status = 'perlu_perbaikan';
    else $o->status = 'ditolak';
    $o->save();

    // Saat disetujui: pastikan member terhubung ke tabel `mitra` (dipakai portal mitra & login)
    if ($aksi === 'setujui') {
      try {
        $member = Member::find($o->member_id);
        if ($member && !(int)($member->mitra_id ?? 0)) {
          $slug = mb_substr((string)$o->slug, 0, 100);
          $mitra = Mitra::where('slug', $slug)->first();
          if (!$mitra) {
            $mitra = new Mitra();
            $mitra->nama = mb_substr((string)$o->nama, 0, 100);
            $mitra->slug = $slug;
            $mitra->logo = $o->logo;
            $mitra->alamat = mb_substr((string)$o->alamat, 0, 255);
            $mitra->nama_pj = mb_substr((string)$o->nama_pj, 0, 150);
            $mitra->email = mb_substr((string)$o->email_pj, 0, 150);
            $mitra->hp = mb_substr((string)$o->hp_pj, 0, 50);
            $mitra->aktif = 1;
            $mitra->save();
          }
          $member->mitra_id = $mitra->id;
          $member->save();
        }
      } catch (\Throwable $e) {
        Log::error('gagal menautkan member ke mitra: '.$e->getMessage());
      }
    }

    try {
      $labels = [
        'setujui' => 'disetujui',
        'perbaikan' => 'perlu diperbaiki',
        'tolak' => 'ditolak',
      ];
      $label = $labels[$aksi] ?? $aksi;
      $body = $aksi === 'setujui'
        ? 'Selamat! Pendaftaran organisasi Anda di Pohon Asuh telah disetujui. Anda sekarang dapat masuk dan mengelola program mitra.'
        : ($aksi === 'perbaikan'
          ? 'Pendaftaran Anda perlu diperbaiki. Silakan cek catatan admin di akun Anda dan perbarui data yang diperlukan.'
          : 'Mohon maaf, pendaftaran organisasi Anda belum dapat disetujui saat ini. Silakan hubungi admin jika Anda memiliki pertanyaan.');

      $html = $this->templateEmail(
        'Update Pendaftaran Mitra — Pohon Asuh',
        'Halo '.htmlspecialchars($o->nama_pj, ENT_QUOTES, 'UTF-8').', status pendaftaran organisasi '.htmlspecialchars($o->nama, ENT_QUOTES, 'UTF-8').' telah berubah menjadi: <strong>'.$label.'</strong>. '.$body,
        $aksi === 'setujui' ? 'Masuk Dashboard Mitra' : 'Lihat Status',
        $aksi === 'setujui' ? 'https://pohonasuh.io/masuk' : 'https://pohonasuh.io/daftar-mitra',
        'Jika ada pertanyaan, hubungi admin Pohon Asuh.'
      );
      $this->kirimEmailResend($o->email_pj, 'Update Pendaftaran Mitra — Pohon Asuh', $html);
    } catch (\Throwable $e) {
      Log::error('kirim email update organisasi gagal: '.$e->getMessage());
    }

    return response()->json(['value'=>'200','pesan'=>'Status diperbarui dan notifikasi dikirim.']);
  }


  // Admin: list pendaftaran organisasi mitra (filter status, q, page)
  public function organisasiListAdmn(Request $request){
    $k = env('ADMIN_API_KEY', '');
    if ($k === '' || !hash_equals($k, (string)$request->header('X-Admin-Key',''))) return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);

    $q = trim((string)$request->input('q', ''));
    $status = trim((string)$request->input('status', ''));
    $page = max(1, (int)$request->input('page', 1));
    $perPage = min(100, max(1, (int)$request->input('per_page', 20)));

    $query = OrganisasiMitra::query()->orderByDesc('id');
    if ($status !== '') {
      $query->where('status', $status);
    }
    if ($q !== '') {
      $query->where(function ($w) use ($q) {
        $w->where('nama', 'like', "%{$q}%")
          ->orWhere('nama_pj', 'like', "%{$q}%")
          ->orWhere('email_pj', 'like', "%{$q}%")
          ->orWhere('jenis', 'like', "%{$q}%")
          ->orWhere('kota', 'like', "%{$q}%")
          ->orWhere('provinsi', 'like', "%{$q}%");
      });
    }
    return response()->json([
      'data' => $query->forPage($page, $perPage)->get(),
      'total' => $query->count(),
    ]);
  }

  // Admin: detail satu pendaftaran organisasi mitra (termasuk data akun member)
  public function organisasiDetailAdmn(Request $request){
    $k = env('ADMIN_API_KEY', '');
    if ($k === '' || !hash_equals($k, (string)$request->header('X-Admin-Key',''))) return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);

    $id = (int)$request->input('id');
    if (!$id) return response()->json(['value'=>'400','pesan'=>'id wajib'], 400);

    $o = OrganisasiMitra::find($id);
    if (!$o) return response()->json(['value'=>'404','pesan'=>'Pendaftaran tidak ditemukan'], 404);

    $member = null;
    if ($o->member_id) {
      $m = Member::find($o->member_id);
      if ($m) {
        $member = [
          'id' => $m->id,
          'name' => $m->name,
          'email' => $m->emaile,
          'hp' => $m->hp,
          'tanggal' => $m->tanggal,
          'tampil' => $m->tampil,
          'status' => $m->status,
        ];
      }
    }

    $assets = [];
    foreach (['logo', 'profil_org', 'dokumen_legal', 'surat_penunjukan'] as $f) {
      if (!empty($o->{$f})) $assets[$f] = $o->{$f};
    }

    return response()->json(['data' => $o, 'member' => $member, 'assets' => $assets]);
  }

  // Admin: kirim permintaan upload ulang dokumen pendukung ke PJ (link 1x pakai, berlaku 24 jam)
  public function requestDokumentok(Request $request){
    $k = env('ADMIN_API_KEY', '');
    if ($k === '' || !hash_equals($k, (string)$request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $id = (int)$request->input('idorga');
    if (!$id) return response()->json(['value'=>'400','pesan'=>'idorga wajib'], 400);
    $o = OrganisasiMitra::find($id);
    if (!$o) return response()->json(['value'=>'404','pesan'=>'Pendaftaran tidak ditemukan'], 404);
    if (empty($o->email_pj)) return response()->json(['value'=>'400','pesan'=>'Email penanggung jawab tidak ada'], 400);

    $token = bin2hex(random_bytes(16));
    DB::table('email_tokens')->where('jenis', 'dokumen_mitra')->where('ref_id', $o->id)->delete();
    DB::table('email_tokens')->insert([
      'email' => $o->email_pj,
      'jenis' => 'dokumen_mitra',
      'token_hash' => hash('sha256', $token),
      'ref_id' => $o->id,
      'created_at' => now(),
    ]);

    $url = 'https://pohonasuh.io/upload-dokumen?token=' . $token;
    $html = $this->templateEmail(
      'Permintaan Upload Dokumen Pendukung',
      'Halo '.htmlspecialchars($o->nama_pj, ENT_QUOTES, 'UTF-8').', admin Pohon Asuh meminta Anda mengunggah dokumen pendukung untuk pendaftaran organisasi '.htmlspecialchars($o->nama, ENT_QUOTES, 'UTF-8').'. Klik tombol di bawah — tautan berlaku 24 jam dan hanya bisa digunakan satu kali.',
      'Buka Halaman Upload Dokumen',
      $url,
      'Jangan bagikan tautan ini. Jika bukan Anda yang mendaftar, abaikan email ini.'
    );
    $ok = $this->kirimEmailResend($o->email_pj, 'Upload Ulang Dokumen Pendukung — Pohon Asuh', $html);
    if (!$ok) {
      // hapus token yang tidak akan pernah terkirim agar tidak menyisakan tautan valid
      DB::table('email_tokens')->where('jenis', 'dokumen_mitra')->where('ref_id', $o->id)->delete();
      Log::warning('minta upload dokumen: email tidak terkirim ke '.$o->email_pj);
      return response()->json(['value'=>'500','pesan'=>'Gagal mengirim email ke '.$o->email_pj.' — periksa konfigurasi Resend.'], 500);
    }

    return response()->json(['value'=>'200','pesan'=>'Email permintaan upload dikirim ke '.$o->email_pj]);
  }

  // Publik: cek token upload dokumen (dipanggil server-side dari halaman upload)
  public function cekTokenDokumen(Request $request){
    $token = trim((string)$request->input('token'));
    if ($token === '') return response()->json(['value'=>'0','pesan'=>'Token wajib diisi.'], 400);
    $row = DB::table('email_tokens')
      ->where('jenis', 'dokumen_mitra')
      ->where('token_hash', hash('sha256', $token))
      ->where('created_at', '>', now()->subHours(24))
      ->first();
    if (!$row) return response()->json(['value'=>'0','pesan'=>'Link tidak valid atau sudah kedaluwarsa.'], 403);
    $o = OrganisasiMitra::find((int)$row->ref_id);
    if (!$o) return response()->json(['value'=>'404','pesan'=>'Pendaftaran tidak ditemukan.'], 404);
    return response()->json([
      'value' => '1',
      'data' => [
        'nama' => $o->nama,
        'jenis' => $o->jenis,
        'email_pj' => $o->email_pj,
        'has_profil' => !empty($o->profil_org),
        'has_legal' => !empty($o->dokumen_legal),
        'has_surat' => !empty($o->surat_penunjukan),
      ],
    ]);
  }

  // Publik: simpan dokumen pendukung dari halaman upload (token 1x pakai, 24 jam)
  public function simpanDokumentok(Request $request){
    $token = trim((string)$request->input('token'));
    if ($token === '') return response()->json(['value'=>'400','pesan'=>'Token wajib diisi.'], 400);
    $row = DB::table('email_tokens')
      ->where('jenis', 'dokumen_mitra')
      ->where('token_hash', hash('sha256', $token))
      ->where('created_at', '>', now()->subHours(24))
      ->first();
    if (!$row) return response()->json(['value'=>'403','pesan'=>'Link tidak valid atau sudah kedaluwarsa.'], 403);
    $o = OrganisasiMitra::find((int)$row->ref_id);
    if (!$o) return response()->json(['value'=>'404','pesan'=>'Pendaftaran tidak ditemukan.'], 404);

    $docLabels = ['profil_org' => 'Profil organisasi', 'dokumen_legal' => 'Dokumen legalitas', 'surat_penunjukan' => 'Surat penunjukan'];

    // validasi seluruh file dulu (gagal = tidak ada file yang terlanjur dipindah)
    foreach ($docLabels as $field => $label) {
      if (!$request->hasFile($field)) continue;
      $f = $request->file($field);
      $ext = strtolower($f->getClientOriginalExtension());
      $exts = $field === 'profil_org' ? ['pdf'] : ['pdf','jpg','jpeg','png','webp'];
      if (!in_array($ext, $exts, true)) {
        return response()->json(['value'=>'400','pesan'=>$label.' harus berformat '.strtoupper(implode('/', $exts))], 400);
      }
      if ($f->getSize() > 5000000) {
        return response()->json(['value'=>'400','pesan'=>$label.' maksimal 5 MB'], 400);
      }
    }

    $changed = 0;
    foreach ($docLabels as $field => $label) {
      if (!$request->hasFile($field)) continue;
      $f = $request->file($field);
      $ext = strtolower($f->getClientOriginalExtension());
      $dest = base_path('public/assets');
      if (!is_dir($dest)) mkdir($dest, 0775, true);
      $name = strtolower($field) . '_' . time() . '_' . substr(md5($f->getClientOriginalName() . microtime()), 0, 6) . '.' . $ext;
      $f->move($dest, $name);
      $old = $o->{$field};
      if ($old) @unlink($dest . '/' . $old);
      $o->{$field} = $name;
      $changed++;
    }
    if ($changed === 0) {
      return response()->json(['value'=>'400','pesan'=>'Pilih minimal satu file untuk diunggah.'], 400);
    }
    $o->save();
    DB::table('email_tokens')->where('id', $row->id)->delete();

    return response()->json(['value'=>'200','pesan'=>'Dokumen berhasil dikirim. Tim admin akan segera memprosesnya.']);
  }

  // Publik: daftar lembaga mitra yang sudah disetujui (untuk landing page)
  public function organisasitampil(Request $request){
    $rows = OrganisasiMitra::where('status', 'disetujui')
      ->select('id', 'nama', 'slug', 'logo', 'jenis', 'bidang_kegiatan', 'provinsi', 'kota', 'website', 'deskripsi')
      ->orderByDesc('id')
      ->limit(36)
      ->get();
    return response()->json(['data' => $rows]);
  }

  // Publik: detail lembaga mitra disetujui berdasarkan slug (profil publik)
  public function organisasibyslug(Request $request){
    $slug = trim((string)$request->query('slug', $request->input('slug')));
    if ($slug === '') return response()->json(['value'=>'400','pesan'=>'slug wajib'], 400);
    $o = OrganisasiMitra::where('slug', $slug)->where('status', 'disetujui')->first();
    if (!$o) return response()->json(['value'=>'404','pesan'=>'Lembaga mitra tidak ditemukan'], 404);
    return response()->json([
      'value' => '200',
      'data' => [
        'id' => $o->id,
        'nama' => $o->nama,
        'slug' => $o->slug,
        'logo' => $o->logo,
        'website' => $o->website,
        'jenis' => $o->jenis,
        'bidang_kegiatan' => $o->bidang_kegiatan,
        'provinsi' => $o->provinsi,
        'kota' => $o->kota,
        'deskripsi' => $o->deskripsi,
        'joined' => optional($o->verified_at ?? $o->created_at)->toDateString(),
      ],
    ]);
  }

  // Admin: hapus akun member (khusus superadmin — dijaga di frontend)
  public function hapusmember(Request $request){
    $k = env('ADMIN_API_KEY', '');
    if ($k === '' || !hash_equals($k, (string)$request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $id = (int)$request->input('idmember');
    $iduser = (int)$request->input('iduser', 0);
    if (!$id) return response()->json(['value'=>'400','pesan'=>'idmember wajib'], 400);
    if ($id === $iduser && $iduser > 0) return response()->json(['value'=>'400','pesan'=>'Tidak bisa menghapus akun Anda sendiri.'], 400);

    $m = Member::find($id);
    if (!$m) return response()->json(['value'=>'404','pesan'=>'Member tidak ditemukan'], 404);
    if ((int)$m->admin >= 1) return response()->json(['value'=>'400','pesan'=>'Akun admin/petugas tidak bisa dihapus — ubah perannya terlebih dahulu.'], 400);
    if (DB::table('organisasi_mitra')->where('member_id', $id)->exists()) {
      return response()->json(['value'=>'400','pesan'=>'Akun terdaftar sebagai organisasi mitra — kelola dari menu Pendaftaran Organisasi Mitra.'], 400);
    }
    if (DB::table('posisi_petugas')->where('idmember', $id)->exists()) {
      return response()->json(['value'=>'400','pesan'=>'Akun terikat pada penugasan petugas — hapus dulu penugasannya.'], 400);
    }
    if ((int)($m->mitra_id ?? 0)) {
      return response()->json(['value'=>'400','pesan'=>'Akun tertaut dengan mitra program — kelola dari menu Mitra dulu.'], 400);
    }

    DB::beginTransaction();
    try {
      $email = (string)$m->emaile;
      DB::table('data_basket')->where('id_member', $id)->delete();   // keranjang (data sementara)
      DB::table('pesan_notif')->where('idmember', $id)->delete();    // notifikasi
      DB::table('kelakuan')->where('idmember', $id)->delete();       // log kelakuan
      DB::table('email_tokens')->where('email', $email)->delete();   // token verifikasi/survei
      DB::table('password_resets')->where('email', $email)->delete();
      $m->delete();
      DB::commit();
    } catch (\Throwable $e) {
      DB::rollBack();
      Log::error('hapusmember gagal: '.$e->getMessage());
      return response()->json(['value'=>'500','pesan'=>'Gagal menghapus member.'], 500);
    }

    return response()->json(['value'=>'200','pesan'=>'Akun '.$m->name.' berhasil dihapus.']);
  }

  // Mitra: batalkan pesanan sendiri (pending maupun approved) — pohon reserved kembali pool.
  public function mitrabatalkanpesanan(Request $request){
    $idmember = (int) $request->input('idmember');
    $id = (int) $request->input('id');
    $alasan = mb_substr(trim((string)$request->input('alasan')), 0, 255);
    if (!$idmember || !$id) return response()->json(['value'=>'400','pesan'=>'idmember dan id wajib'], 400);
    if ($alasan === '') return response()->json(['value'=>'400','pesan'=>'Alasan pembatalan wajib diisi'], 400);

    $req = DB::table('mitra_pesanan')->where('id', $id)->where('idmember', $idmember)->first();
    if (!$req) return response()->json(['value'=>'404','pesan'=>'Pesanan tidak ditemukan'], 404);
    if (!in_array($req->status, ['pending', 'approved'], true)) {
      return response()->json(['value'=>'400','pesan'=>'Pesanan sudah diproses atau dibatalkan sebelumnya'], 400);
    }

    DB::beginTransaction();
    try {
      $released = 0;
      if ($req->status === 'approved' && (int) $req->jumlah > 0) {
        // 1) Hold baru (ada idpesanan) — cocok persis.
        $holds = DB::table('mitra_hold_request')
          ->where('idpesanan', $req->id)
          ->where('status', 'approved')
          ->get();

        // 2) Fallback untuk hold lama tanpa idpesanan (paket member+program terurut).
        if ($holds->count() < (int) $req->jumlah) {
          $sisa = (int) $req->jumlah - $holds->count();
          $oldQuery = DB::table('mitra_hold_request')
            ->where('mitra_id', $req->mitra_id)
            ->where('idmember', $idmember)
            ->whereNull('idpesanan')
            ->where('status', 'approved');
          if (!empty($req->program_id)) $oldQuery->where('program_id', $req->program_id);
          else $oldQuery->whereNull('program_id');
          $oldHolds = $oldQuery->orderBy('id')->limit($sisa)->get();
          $holds = $holds->concat($oldHolds);
        }

        foreach ($holds as $h) {
          $updated = DB::table('data_pohon')
            ->where('idpohon', $h->idpohon)
            ->where('mitra_id', $req->mitra_id)
            ->where('adopted', 'reserved')
            ->update([
              'adopted' => 'available',
              'mitra_id' => null,
              'reserved_name' => null,
              'reserved_at' => null,
              'reserved_admin' => 0,
              'tgl_pesan' => null,
            ]);
          $released += $updated;
        }

        DB::table('mitra_hold_request')
          ->whereIn('id', $holds->pluck('id'))
          ->update(['status' => 'cancelled', 'updated_at' => now()]);
      }

      DB::table('mitra_pesanan')->where('id', $id)->update([
        'status' => 'cancelled',
        'catatan' => ($req->catatan ? $req->catatan . "\n" : '') . '[Pembatalan] ' . $alasan,
        'updated_at' => now(),
      ]);
      DB::commit();
    } catch (\Throwable $e) {
      DB::rollBack();
      Log::error('mitrabatalkanpesanan gagal: '.$e->getMessage());
      return response()->json(['value'=>'500','pesan'=>'Gagal membatalkan pesanan'], 500);
    }

    return response()->json(['value'=>'200','pesan'=>'Pesanan dibatalkan. '.$released.' pohon dikembalikan ke pool.']);
  }

  // Mitra: riwayat pemesanan (filter status/q + pagination) — scoped ke mitra sendiri
  // Mitra: hapus (soft-delete) pesanan sendiri — status 'dihapus'.
  // Pohon reserved ikut dilepaskan supaya bisa dipesan kembali.
  public function mitrahapuspesanan(Request $request){
    $idmember = (int) $request->input('idmember');
    $id = (int) $request->input('id');
    if (!$idmember || !$id) return response()->json(['value'=>'400','pesan'=>'idmember dan id wajib'], 400);

    $req = DB::table('mitra_pesanan')->where('id', $id)->where('idmember', $idmember)->first();
    if (!$req) return response()->json(['value'=>'404','pesan'=>'Pesanan tidak ditemukan'], 404);
    if ($req->status === 'dihapus') return response()->json(['value'=>'400','pesan'=>'Pesanan sudah dihapus'], 400);

    DB::beginTransaction();
    try {
      $released = 0;
      if ($req->status === 'approved' && (int) $req->jumlah > 0) {
        $holds = DB::table('mitra_hold_request')
          ->where('idpesanan', $req->id)
          ->where('status', 'approved')
          ->get();
        if ($holds->count() < (int) $req->jumlah) {
          $sisa = (int) $req->jumlah - $holds->count();
          $oldQuery = DB::table('mitra_hold_request')
            ->where('mitra_id', $req->mitra_id)
            ->where('idmember', $idmember)
            ->whereNull('idpesanan')
            ->where('status', 'approved');
          if (!empty($req->program_id)) $oldQuery->where('program_id', $req->program_id);
          else $oldQuery->whereNull('program_id');
          $holds = $holds->concat($oldQuery->orderBy('id')->limit($sisa)->get());
        }
        foreach ($holds as $h) {
          $released += DB::table('data_pohon')
            ->where('idpohon', $h->idpohon)
            ->where('mitra_id', $req->mitra_id)
            ->where('adopted', 'reserved')
            ->update([
              'adopted' => 'available',
              'mitra_id' => null,
              'reserved_name' => null,
              'reserved_at' => null,
              'reserved_admin' => 0,
              'tgl_pesan' => null,
            ]);
        }
        DB::table('mitra_hold_request')->whereIn('id', $holds->pluck('id'))
          ->update(['status' => 'cancelled', 'updated_at' => now()]);
      }
      DB::table('mitra_pesanan')->where('id', $id)->update([
        'status' => 'dihapus',
        'updated_at' => now(),
      ]);
      DB::commit();
    } catch (\Throwable $e) {
      DB::rollBack();
      Log::error('mitrahapuspesanan gagal: '.$e->getMessage());
      return response()->json(['value'=>'500','pesan'=>'Gagal menghapus pesanan'], 500);
    }
    return response()->json(['value'=>'200','pesan'=>'Pesanan dihapus. '.$released.' pohon dikembalikan ke pool.']);
  }

  // ===== Pembayaran DP mitra =====
  // Mitra membuat invoice Mayar untuk DP online. Idempoten: link lama
  // dikembalikan bila DP untuk pesanan ini masih menunggu.
  // ===== Audit log =====
  // Ubah endpoint teknis menjadi kalimat aktivitas yang mudah dibaca.
  private function labelAksiAudit($endpoint, $method = 'POST')
  {
    $map = [
      'koreksi-manual' => 'Koreksi data oleh admin',
      'tambahprogrammitra' => 'Menambah program mitra',
      'editprogrammitra' => 'Mengubah program mitra',
      'hapusprogrammitra' => 'Menghapus program mitra',
      'mitrarequesorder' => 'Mengajukan pemesanan pohon',
      'mitraapprovepesanan' => 'Menyetujui & mengalokasikan pesanan',
      'mitrarejectpesanan' => 'Menolak pesanan mitra',
      'mitrabatalkanpesanan' => 'Membatalkan pesanan',
      'hapuspesanmitra' => 'Menghapus pesanan',
      'inputadopsimitraself' => 'Input data pengadopsi',
      'inputadopsimitra' => 'Input data pengadopsi',
      'verifikasiadopsimitra' => 'Memverifikasi adopsi mitra',
      'ajukandp' => 'Mengajukan pembayaran DP',
      'bayardponline' => 'Membuat tagihan DP online',
      'verifikasidp' => 'Memverifikasi pembayaran DP',
      'ajukanperpanjangan' => 'Mengajukan perpanjangan program',
      'verifikasiperpanjangan' => 'Memverifikasi perpanjangan program',
      'tambahprovinsi' => 'Menambah data provinsi',
      'editprovinsi' => 'Mengubah data provinsi',
      'hapusprovinsi' => 'Menghapus data provinsi',
      'hapustransaksitidakjadi' => 'Membatalkan transaksi/invoice',
      'uploadbuktitransfer' => 'Unggah bukti transfer',
      'createinvoice' => 'Membuat tagihan online',
      'loginuser' => 'Login ke sistem',
      'register' => 'Registrasi akun baru',
      'tambahlokasi' => 'Menambah data lokasi',
      'editlokasi' => 'Mengubah data lokasi',
      'hapuslokasi' => 'Menghapus data lokasi',
      'tambahmitra' => 'Menambah data mitra',
      'editmitra' => 'Mengubah data mitra',
      'hapusmitra' => 'Menghapus data mitra',
      'verivication' => 'Memverifikasi pembayaran adopsi',
      'batalverivication' => 'Membatalkan verifikasi adopsi',
    ];
    $ep = strtolower((string) $endpoint);
    foreach ($map as $key => $label) {
      if (str_contains($ep, $key)) return $label;
    }
    if (str_contains($ep, 'tambah')) return 'Menambah data';
    if (str_contains($ep, 'edit') || str_contains($ep, 'update')) return 'Mengubah data';
    if (str_contains($ep, 'hapus') || str_contains($ep, 'delete')) return 'Menghapus data';
    if (str_contains($ep, 'verifikasi') || str_contains($ep, 'approve')) return 'Memverifikasi data';
    return strtoupper((string) $method) === 'DELETE' ? 'Menghapus data' : 'Menyimpan perubahan';
  }


  // ===================== Daftar invoice & penghapusan 2 admin =====================
  // Penghapusan invoice wajib diajukan satu admin lalu disetujui admin LAIN.
  // Semua endpoint memerlukan header X-Admin-Key (dipanggil server frontend).
  // Keterangan rinci dititipkan ke middleware AuditLog via request attributes.

  private function cekKunciAdmin(Request $request){
    $k = env('ADMIN_API_KEY','');
    if ($k === '' || !hash_equals($k, (string) $request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    return null;
  }

  private function adminAktif($id){
    $id = (int) $id;
    if ($id <= 0) return null;
    $m = Member::find($id);
    if (!$m || (int) $m->admin !== 1 || (int) ($m->aktif ?? 1) !== 1) return null;
    return $m;
  }

  private function catatAuditRinci(Request $request, $keterangan, $detail = null, $mitraId = null){
    $request->attributes->set('audit_keterangan', $keterangan);
    if ($detail !== null) $request->attributes->set('audit_detail', $detail);
    if ($mitraId) $request->attributes->set('audit_mitra_id', (int) $mitraId);
  }

  // Ringkasan invoice + daftar penghalang penghapusan.
  private function ringkasanInvoice($invoice){
    $conf = DB::table('confirmation')->where('invoice', $invoice)->orderBy('id')->first();
    if (!$conf) return null;
    $rows = DB::table('data_adopsi as d')
      ->leftJoin('data_pohon as p', 'p.idpohon', '=', 'd.idpohon')
      ->where('d.invoice', $invoice)
      ->orderBy('d.id')
      ->get(['d.id','d.idpohon','d.nama','d.nama_sertifikat','d.email','d.price','d.dur','d.desa','d.certnum',
             'd.proses','d.mitra_id','d.program_id','d.pesanan_id','d.tgl_adopt','d.tgl_exp','p.localname','p.adopted']);
    $ids = $rows->pluck('id')->all();
    $mitraId = (int) ($rows->pluck('mitra_id')->filter()->first() ?? 0);
    $mitraNama = $mitraId ? DB::table('mitra')->where('id', $mitraId)->value('nama') : null;

    $penghalang = [];
    if ($ids) {
      $tagging = DB::table('foto_tagging')->whereIn('idadopsi', $ids)->count();
      if ($tagging) $penghalang[] = "Sudah ada {$tagging} foto tagging lapangan untuk pohon di invoice ini.";
      $btor = DB::table('btor_order')->whereIn('idadopsi', $ids)->count();
      if ($btor) $penghalang[] = "Pohon di invoice ini sudah masuk {$btor} laporan BTOR.";
      $bayarTag = DB::table('pembayaran_tagging')->whereIn('idadopsi', $ids)->count();
      if ($bayarTag) $penghalang[] = "Sudah ada {$bayarTag} catatan pembayaran tagging petugas.";
      $siapTagging = $rows->filter(fn($r) => (int) $r->proses >= 2)->count();
      if ($siapTagging) $penghalang[] = "{$siapTagging} pohon sudah masuk tahap tagging/terverifikasi lapangan.";
    }
    $dp = DB::table('pembayaran')->where('invoice', $invoice)->count();
    if ($dp) $penghalang[] = "Invoice ini terkait {$dp} pembayaran DP mitra.";

    return [
      'invoice' => $invoice,
      'confirmation' => (array) $conf,
      'mitra_id' => $mitraId ?: null,
      'mitra_nama' => $mitraNama,
      'adopsi' => $rows->map(fn($r) => (array) $r)->all(),
      'jumlah_pohon' => count($ids),
      'total' => (int) $conf->price,
      'penghalang' => $penghalang,
    ];
  }

  public function admininvoicelist(Request $request){
    if ($r = $this->cekKunciAdmin($request)) return $r;
    $q = trim((string) $request->query('q', ''));
    $status = trim((string) $request->query('status', ''));
    $jenis = trim((string) $request->query('jenis', ''));
    $perPage = min(100, max(10, (int) $request->query('per_page', 25)));

    $query = DB::table('confirmation as c')
      ->select('c.id','c.invoice','c.name','c.email','c.methode','c.price','c.jml_pohon','c.tanggal','c.tgl_pesan','c.confirmation','c.created_at')
      ->selectRaw('(SELECT COUNT(*) FROM data_adopsi d WHERE d.invoice = c.invoice) AS jml_adopsi')
      ->selectRaw('(SELECT MAX(d.mitra_id) FROM data_adopsi d WHERE d.invoice = c.invoice) AS mitra_id')
      ->selectRaw("(SELECT ph.id FROM pengajuan_hapus_invoice ph WHERE ph.invoice = c.invoice AND ph.status = 'menunggu' LIMIT 1) AS pengajuan_id")
      ->orderByDesc('c.id');
    if ($q !== '') {
      $query->where(function ($w) use ($q) {
        $w->where('c.invoice', 'like', "%{$q}%")
          ->orWhere('c.name', 'like', "%{$q}%")
          ->orWhere('c.email', 'like', "%{$q}%")
          ->orWhereExists(function ($e) use ($q) {
            $e->from('data_adopsi as d')->whereColumn('d.invoice', 'c.invoice')
              ->where(function ($x) use ($q) {
                $x->where('d.idpohon', 'like', "%{$q}%")->orWhere('d.nama', 'like', "%{$q}%")->orWhere('d.certnum', 'like', "%{$q}%");
              });
          });
      });
    }
    if ($status === 'lunas') $query->where('c.confirmation', 'yes');
    elseif ($status === 'batal') $query->where('c.confirmation', 'cancel');
    elseif ($status === 'menunggu') $query->whereNotIn('c.confirmation', ['yes','cancel']);
    if ($jenis === 'mitra') $query->where('c.methode', 'Mitra');
    elseif ($jenis === 'donor') $query->where('c.methode', '<>', 'Mitra');

    $rows = $query->paginate($perPage);
    $mitraIds = collect($rows->items())->pluck('mitra_id')->filter()->unique()->all();
    $namaMitra = $mitraIds ? DB::table('mitra')->whereIn('id', $mitraIds)->pluck('nama', 'id') : collect();
    $items = array_map(function ($r) use ($namaMitra) {
      $a = (array) $r;
      $a['mitra_nama'] = $a['mitra_id'] ? ($namaMitra[$a['mitra_id']] ?? null) : null;
      return $a;
    }, $rows->items());
    $menunggu = DB::table('pengajuan_hapus_invoice')->where('status', 'menunggu')->count();
    return response()->json(['value'=>'200','data'=>$items,'total'=>$rows->total(),'page'=>$rows->currentPage(),'per_page'=>$perPage,'pengajuan_menunggu'=>$menunggu]);
  }

  public function admininvoicedetail(Request $request){
    if ($r = $this->cekKunciAdmin($request)) return $r;
    $invoice = trim((string) $request->query('invoice', ''));
    if ($invoice !== '' && $invoice[0] !== '#') $invoice = '#'.$invoice;
    $ring = $this->ringkasanInvoice($invoice);
    $riwayat = DB::table('pengajuan_hapus_invoice')->where('invoice', $invoice)->orderByDesc('id')
      ->get(['id','invoice','alasan','diajukan_oleh','diajukan_nama','status','diputus_oleh','diputus_nama','diputus_at','catatan_putusan','created_at']);
    if (!$ring && $riwayat->isEmpty()) return response()->json(['value'=>'404','pesan'=>'Invoice tidak ditemukan'], 404);
    return response()->json(['value'=>'200','data'=>$ring,'riwayat'=>$riwayat]);
  }

  public function ajukanhapusinvoice(Request $request){
    if ($r = $this->cekKunciAdmin($request)) return $r;
    $admin = $this->adminAktif($request->input('idadmin'));
    if (!$admin) return response()->json(['value'=>'403','pesan'=>'Hanya admin aktif yang dapat mengajukan'], 403);
    $invoice = trim((string) $request->input('invoice'));
    if ($invoice !== '' && $invoice[0] !== '#') $invoice = '#'.$invoice;
    $alasan = trim((string) $request->input('alasan'));
    if (mb_strlen($alasan) < 10) return response()->json(['value'=>'400','pesan'=>'Alasan wajib diisi minimal 10 karakter'], 400);
    $alasan = mb_substr($alasan, 0, 2000);

    $ring = $this->ringkasanInvoice($invoice);
    if (!$ring) return response()->json(['value'=>'404','pesan'=>'Invoice tidak ditemukan'], 404);
    if ($ring['penghalang']) {
      return response()->json(['value'=>'400','pesan'=>'Invoice tidak bisa dihapus lewat menu ini: '.implode(' ', $ring['penghalang'])], 400);
    }
    if (DB::table('pengajuan_hapus_invoice')->where('invoice', $invoice)->where('status', 'menunggu')->exists()) {
      return response()->json(['value'=>'400','pesan'=>'Sudah ada pengajuan penghapusan yang menunggu untuk invoice ini'], 400);
    }

    $id = DB::table('pengajuan_hapus_invoice')->insertGetId([
      'invoice' => $invoice,
      'confirmation_id' => $ring['confirmation']['id'] ?? null,
      'alasan' => $alasan,
      'diajukan_oleh' => $admin->id,
      'diajukan_nama' => $admin->name,
      'status' => 'menunggu',
      'ringkasan' => json_encode($ring, JSON_UNESCAPED_UNICODE),
      'mitra_id' => $ring['mitra_id'],
      'created_at' => now(),
      'updated_at' => now(),
    ]);
    $pemilik = $ring['mitra_nama'] ?: ($ring['confirmation']['name'] ?? '-');
    $this->catatAuditRinci($request,
      "Mengajukan penghapusan invoice {$invoice} ({$pemilik}), {$ring['jumlah_pohon']} pohon, total Rp ".number_format($ring['total'], 0, ',', '.').". Alasan: {$alasan}. Menunggu persetujuan admin lain (pengajuan #{$id}).",
      ['pengajuan_id' => $id, 'ringkasan' => $ring]);
    return response()->json(['value'=>'200','pesan'=>'Pengajuan penghapusan terkirim. Menunggu persetujuan admin lain.','id'=>$id]);
  }

  public function batalkanpengajuanhapus(Request $request){
    if ($r = $this->cekKunciAdmin($request)) return $r;
    $admin = $this->adminAktif($request->input('idadmin'));
    if (!$admin) return response()->json(['value'=>'403','pesan'=>'Hanya admin aktif'], 403);
    $p = DB::table('pengajuan_hapus_invoice')->where('id', (int) $request->input('id'))->first();
    if (!$p) return response()->json(['value'=>'404','pesan'=>'Pengajuan tidak ditemukan'], 404);
    if ($p->status !== 'menunggu') return response()->json(['value'=>'400','pesan'=>'Pengajuan sudah diputuskan'], 400);
    if ((int) $p->diajukan_oleh !== (int) $admin->id) return response()->json(['value'=>'403','pesan'=>'Hanya pengaju yang dapat membatalkan pengajuannya'], 403);
    DB::table('pengajuan_hapus_invoice')->where('id', $p->id)->update([
      'status' => 'dibatalkan', 'diputus_oleh' => $admin->id, 'diputus_nama' => $admin->name, 'diputus_at' => now(), 'updated_at' => now(),
    ]);
    $this->catatAuditRinci($request, "Membatalkan pengajuan penghapusan invoice {$p->invoice} (pengajuan #{$p->id}).", ['pengajuan_id' => $p->id]);
    return response()->json(['value'=>'200','pesan'=>'Pengajuan dibatalkan']);
  }

  public function putuskanhapusinvoice(Request $request){
    if ($r = $this->cekKunciAdmin($request)) return $r;
    $admin = $this->adminAktif($request->input('idadmin'));
    if (!$admin) return response()->json(['value'=>'403','pesan'=>'Hanya admin aktif yang dapat memutuskan'], 403);
    $keputusan = (string) $request->input('keputusan');
    if (!in_array($keputusan, ['setuju', 'tolak'], true)) return response()->json(['value'=>'400','pesan'=>'Keputusan tidak valid'], 400);
    $catatan = mb_substr(trim((string) $request->input('catatan')), 0, 2000);
    if ($keputusan === 'tolak' && mb_strlen($catatan) < 5) return response()->json(['value'=>'400','pesan'=>'Alasan penolakan wajib diisi'], 400);

    $lock = DB::selectOne("SELECT GET_LOCK('hapus_invoice', 10) AS l");
    if (!$lock || !(int) $lock->l) return response()->json(['value'=>'409','pesan'=>'Sistem sibuk, coba lagi'], 409);
    try {
      $p = DB::table('pengajuan_hapus_invoice')->where('id', (int) $request->input('id'))->first();
      if (!$p) return response()->json(['value'=>'404','pesan'=>'Pengajuan tidak ditemukan'], 404);
      if ($p->status !== 'menunggu') return response()->json(['value'=>'400','pesan'=>'Pengajuan sudah diputuskan sebelumnya'], 400);
      if ((int) $p->diajukan_oleh === (int) $admin->id) {
        return response()->json(['value'=>'403','pesan'=>'Pengaju tidak boleh memutuskan pengajuannya sendiri. Minta admin lain untuk menyetujui.'], 403);
      }

      if ($keputusan === 'tolak') {
        DB::table('pengajuan_hapus_invoice')->where('id', $p->id)->update([
          'status' => 'ditolak', 'diputus_oleh' => $admin->id, 'diputus_nama' => $admin->name, 'diputus_at' => now(),
          'catatan_putusan' => $catatan, 'updated_at' => now(),
        ]);
        $this->catatAuditRinci($request,
          "Menolak pengajuan penghapusan invoice {$p->invoice} dari {$p->diajukan_nama} (pengajuan #{$p->id}). Alasan penolakan: {$catatan}.",
          ['pengajuan_id' => $p->id]);
        return response()->json(['value'=>'200','pesan'=>'Pengajuan ditolak. Invoice tidak diubah.']);
      }

      $invoice = $p->invoice;
      $ring = $this->ringkasanInvoice($invoice);
      if (!$ring) return response()->json(['value'=>'404','pesan'=>'Invoice sudah tidak ada'], 404);
      if ($ring['penghalang']) {
        return response()->json(['value'=>'400','pesan'=>'Invoice tidak bisa dihapus: '.implode(' ', $ring['penghalang'])], 400);
      }

      $hasil = DB::transaction(function () use ($invoice, $ring, $p, $admin, $catatan) {
        $adopsi = DB::table('data_adopsi')->where('invoice', $invoice)->lockForUpdate()->get();
        $ids = $adopsi->pluck('id')->all();
        $pohonIds = $adopsi->pluck('idpohon')->filter()->unique()->values()->all();
        $pesananIds = $adopsi->pluck('pesanan_id')->filter()->unique()->values()->all();
        $mitraId = (int) ($adopsi->pluck('mitra_id')->filter()->first() ?? 0);

        $snapshot = [
          'data_adopsi' => $adopsi->map(fn($r) => (array) $r)->all(),
          'confirmation' => DB::table('confirmation')->where('invoice', $invoice)->get()->map(fn($r) => (array) $r)->all(),
          'data_pohon' => $pohonIds ? DB::table('data_pohon')->whereIn('idpohon', $pohonIds)
              ->get(['id','idpohon','adopted','mitra_id','pengasuh','nama','invoice','tgl_adopt','tgl_pesan','reserved_name','reserved_at','reserved_admin','dur','methode','proses','price','gfrom'])
              ->map(fn($r) => (array) $r)->all() : [],
          'mitra_hold_request' => $pohonIds ? DB::table('mitra_hold_request')->whereIn('idpohon', $pohonIds)->where('status', 'approved')->get()->map(fn($r) => (array) $r)->all() : [],
          'mitra_pesanan' => $pesananIds ? DB::table('mitra_pesanan')->whereIn('id', $pesananIds)->get()->map(fn($r) => (array) $r)->all() : [],
          'sertifikat_files' => DB::table('sertifikat_files')->whereIn('certnum', $adopsi->pluck('certnum')->filter()->unique()->all())->get()->map(fn($r) => (array) $r)->all(),
        ];

        DB::table('data_adopsi')->where('invoice', $invoice)->delete();

        // Pohon kembali available bila tidak ada adopsi aktif lain & tidak dipegang pihak lain.
        $dikembalikan = []; $tetap = [];
        foreach ($pohonIds as $idp) {
          $aktifLain = DB::table('data_adopsi')->where('idpohon', $idp)->where('tgl_exp', '>=', date('Y-m-d'))->exists();
          $pohon = DB::table('data_pohon')->where('idpohon', $idp)->first();
          $milikLain = $pohon && $pohon->mitra_id && $mitraId && (int) $pohon->mitra_id !== $mitraId;
          $invLain = $pohon && trim((string) $pohon->invoice) !== '' && trim((string) $pohon->invoice) !== $invoice;
          if (!$pohon || $aktifLain || $milikLain || $invLain) { $tetap[] = $idp; continue; }
          DB::table('data_pohon')->where('idpohon', $idp)->update([
            'adopted' => 'available', 'mitra_id' => null, 'pengasuh' => '0', 'nama' => '', 'invoice' => '',
            'tgl_adopt' => '0000-00-00', 'tgl_pesan' => '0000-00-00', 'reserved_name' => null, 'reserved_at' => null,
            'reserved_admin' => 0, 'dur' => 0, 'methode' => '-', 'proses' => 0, 'price' => '0', 'gfrom' => 0,
          ]);
          $dikembalikan[] = $idp;
        }

        if ($pohonIds) {
          $hq = DB::table('mitra_hold_request')->whereIn('idpohon', $pohonIds)->where('status', 'approved');
          if ($pesananIds) $hq->whereIn('idpesanan', $pesananIds);
          elseif ($mitraId) $hq->where('mitra_id', $mitraId);
          else $hq->whereRaw('1 = 0');
          $hq->update(['status' => 'cancelled', 'updated_at' => now()]);
        }

        $pesananDihapus = [];
        foreach ($pesananIds as $pid) {
          if (DB::table('data_adopsi')->where('pesanan_id', $pid)->exists()) continue;
          $ps = DB::table('mitra_pesanan')->where('id', $pid)->first();
          if (!$ps) continue;
          DB::table('mitra_pesanan')->where('id', $pid)->update([
            'status' => 'dihapus',
            'catatan' => ($ps->catatan ? $ps->catatan."\n" : '').'[Hapus invoice '.$invoice.'] '.$p->alasan,
            'updated_at' => now(),
          ]);
          $pesananDihapus[] = (int) $pid;
        }

        DB::table('confirmation')->where('invoice', $invoice)->delete();

        $hasil = [
          'snapshot' => $snapshot,
          'pohon_dikembalikan' => $dikembalikan,
          'pohon_tidak_dikembalikan' => $tetap,
          'pesanan_dihapus' => $pesananDihapus,
          'adopsi_dihapus' => count($ids),
        ];
        DB::table('pengajuan_hapus_invoice')->where('id', $p->id)->update([
          'status' => 'disetujui', 'diputus_oleh' => $admin->id, 'diputus_nama' => $admin->name, 'diputus_at' => now(),
          'catatan_putusan' => $catatan ?: null, 'hasil' => json_encode($hasil, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
        ]);
        return $hasil;
      });

      $pemilik = $ring['mitra_nama'] ?: ($ring['confirmation']['name'] ?? '-');
      $daftar = implode('; ', array_map(function ($a) {
        $nama = trim((string) ($a['nama_sertifikat'] ?: $a['nama'])) ?: '-';
        return $a['idpohon'].' ('.$nama.($a['certnum'] ? ', sert. '.$a['certnum'] : '').')';
      }, $ring['adopsi']));
      $ket = "Invoice {$invoice} ({$pemilik}) DIHAPUS. Diajukan oleh {$p->diajukan_nama} pada ".date('d/m/Y H:i', strtotime($p->created_at))
        .", disetujui oleh {$admin->name}. Alasan: {$p->alasan}."
        ." Adopsi dihapus ({$hasil['adopsi_dihapus']}): ".($daftar ?: '-')."."
        ." Pohon kembali available: ".($hasil['pohon_dikembalikan'] ? implode(', ', $hasil['pohon_dikembalikan']) : '-')."."
        .($hasil['pohon_tidak_dikembalikan'] ? ' Pohon tidak dikembalikan (masih ada adopsi aktif/pemilik lain): '.implode(', ', $hasil['pohon_tidak_dikembalikan']).'.' : '')
        .($hasil['pesanan_dihapus'] ? ' Pesanan mitra ditandai dihapus: #'.implode(', #', $hasil['pesanan_dihapus']).'.' : '')
        ." Pembayaran Rp ".number_format($ring['total'], 0, ',', '.')." dihapus dari data invoice."
        .($catatan ? " Catatan persetujuan: {$catatan}." : '')
        ." (pengajuan #{$p->id})";
      $this->catatAuditRinci($request, $ket, ['pengajuan_id' => $p->id] + $hasil, $ring['mitra_id']);
      return response()->json(['value'=>'200','pesan'=>'Pengajuan disetujui. Invoice '.$invoice.' telah dihapus.','hasil'=>[
        'pohon_dikembalikan' => $hasil['pohon_dikembalikan'], 'pohon_tidak_dikembalikan' => $hasil['pohon_tidak_dikembalikan'],
        'pesanan_dihapus' => $hasil['pesanan_dihapus'], 'adopsi_dihapus' => $hasil['adopsi_dihapus'],
      ]]);
    } catch (\Throwable $e) {
      Log::error('putuskanhapusinvoice gagal: '.$e->getMessage());
      return response()->json(['value'=>'500','pesan'=>'Gagal memproses pengajuan: '.$e->getMessage()], 500);
    } finally {
      DB::selectOne("SELECT RELEASE_LOCK('hapus_invoice')");
    }
  }

  public function pengajuanhapuslist(Request $request){
    if ($r = $this->cekKunciAdmin($request)) return $r;
    $status = trim((string) $request->query('status', ''));
    $perPage = min(100, max(10, (int) $request->query('per_page', 25)));
    $q = DB::table('pengajuan_hapus_invoice')->orderByDesc('id');
    if ($status === 'riwayat') $q->where('status', '<>', 'menunggu');
    elseif ($status !== '') $q->where('status', $status);
    $rows = $q->paginate($perPage);
    $items = array_map(function ($r) {
      $a = (array) $r;
      $ring = json_decode((string) ($a['ringkasan'] ?? ''), true) ?: [];
      $a['ringkasan'] = [
        'mitra_nama' => $ring['mitra_nama'] ?? null,
        'pemesan' => $ring['confirmation']['name'] ?? null,
        'jumlah_pohon' => $ring['jumlah_pohon'] ?? 0,
        'total' => $ring['total'] ?? 0,
        'adopsi' => array_map(fn($x) => [
          'idpohon' => $x['idpohon'] ?? '', 'nama' => trim((string) (($x['nama_sertifikat'] ?? '') ?: ($x['nama'] ?? ''))),
          'certnum' => $x['certnum'] ?? null, 'price' => (int) ($x['price'] ?? 0), 'localname' => $x['localname'] ?? null,
        ], $ring['adopsi'] ?? []),
      ];
      $hasil = json_decode((string) ($a['hasil'] ?? ''), true) ?: null;
      $a['hasil'] = $hasil ? [
        'pohon_dikembalikan' => $hasil['pohon_dikembalikan'] ?? [],
        'pohon_tidak_dikembalikan' => $hasil['pohon_tidak_dikembalikan'] ?? [],
        'pesanan_dihapus' => $hasil['pesanan_dihapus'] ?? [],
        'adopsi_dihapus' => $hasil['adopsi_dihapus'] ?? 0,
      ] : null;
      return $a;
    }, $rows->items());
    return response()->json(['value'=>'200','data'=>$items,'total'=>$rows->total(),'page'=>$rows->currentPage(),'per_page'=>$perPage,
      'menunggu'=>DB::table('pengajuan_hapus_invoice')->where('status','menunggu')->count()]);
  }

  public function auditlog(Request $request){
    $k = env('ADMIN_API_KEY','');
    if ($k === '' || !hash_equals($k, (string) $request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $q = trim((string) $request->input('q', $request->query('q', '')));
    $role = trim((string) $request->input('role', $request->query('role', '')));
    $perPage = min(100, max(10, (int) $request->input('per_page', 30)));
    $query = DB::table('audit_logs')->orderByDesc('id');
    if ($q !== '') {
      $query->where(function ($w) use ($q) {
        $w->where('user_name', 'like', "%{$q}%")
          ->orWhere('endpoint', 'like', "%{$q}%")
          ->orWhere('user_id', 'like', "%{$q}%")
          ->orWhere('keterangan', 'like', "%{$q}%");
      });
    }
    if ($role !== '') $query->where('role', $role);
    // Hanya entri yang punya keterangan rinci (koreksi data, dsb.).
    if ((string) $request->input('rinci', $request->query('rinci', '')) === '1') {
      $query->whereNotNull('keterangan');
    }
    $rows = $query->paginate($perPage);
    $items = array_map(function ($r) {
      $arr = (array) $r;
      $arr['aksi'] = $this->labelAksiAudit($arr['endpoint'] ?? '', $arr['method'] ?? 'POST');
      return $arr;
    }, $rows->items());
    return response()->json([
      'value' => '200',
      'data' => $items,
      'total' => $rows->total(),
      'page' => $rows->currentPage(),
      'per_page' => $perPage,
    ]);
  }

  public function auditlogsaya(Request $request){
    $idmember = (int) $request->input('idmember');
    if (!$idmember) return response()->json(['value'=>'400','pesan'=>'idmember wajib'], 400);
    // Aktivitas akun sendiri + catatan berketerangan yang ditujukan ke mitra
    // akun ini (mis. koreksi data oleh admin). Detail internal tidak dikirim.
    $mitraId = (int) (Member::where('id', $idmember)->value('mitra_id') ?? 0);
    $rows = DB::table('audit_logs')
      ->where(function ($w) use ($idmember, $mitraId) {
        $w->where('user_id', $idmember);
        if ($mitraId > 0) {
          $w->orWhere(function ($m) use ($mitraId) {
            $m->where('mitra_id', $mitraId)->whereNotNull('keterangan');
          });
        }
      })
      ->orderByDesc('id')->limit(100)->get();
    $items = $rows->map(function ($r) use ($idmember) {
      $arr = (array) $r;
      $arr['aksi'] = $this->labelAksiAudit($arr['endpoint'] ?? '', $arr['method'] ?? 'POST');
      $arr['oleh_admin'] = (int) ($arr['user_id'] ?? 0) !== $idmember;
      unset($arr['detail'], $arr['ip']);
      return $arr;
    })->all();
    return response()->json(['value'=>'200','data'=>$items]);
  }

  public function bayardponline(Request $request){
    $apikey = trim((string)env('MAYAR_API_KEY'));
    if ($apikey === '') {
      return response()->json(['value'=>'500','pesan'=>'MAYAR_API_KEY belum dikonfigurasi'], 500);
    }
    $idmember = (int) $request->input('idmember');
    $id = (int) $request->input('id');
    $jumlah = (float) $request->input('jumlah');
    $invoice = trim((string) $request->input('invoice'));
    if (!$idmember || !$id || $jumlah <= 0) {
      return response()->json(['value'=>'400','pesan'=>'Pesanan dan nominal DP wajib diisi'], 400);
    }
    $req = DB::table('mitra_pesanan')->where('id', $id)->where('idmember', $idmember)->first();
    if (!$req) return response()->json(['value'=>'404','pesan'=>'Pesanan tidak ditemukan'], 404);
    if ($req->status === 'dihapus') return response()->json(['value'=>'400','pesan'=>'Pesanan sudah dihapus'], 400);

    $existing = DB::table('pembayaran')
      ->where('pesanan_id', $id)->where('jenis', 'DP')->where('metode', 'online')
      ->where('status', 'menunggu')->whereNotNull('link_invoice')
      ->orderByDesc('id')->first();
    if ($existing) {
      return response()->json(['value'=>'200','id'=>$existing->id,'link'=>$existing->link_invoice,'pesan'=>'Gunakan tagihan DP yang sudah dibuat']);
    }

    $member = Member::find($idmember);
    $mitra = Mitra::find($req->mitra_id);
    $ref = 'DP-' . time() . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    $rowId = DB::table('pembayaran')->insertGetId([
      'pesanan_id'=>$id,
      'mitra_id'=>$req->mitra_id,
      'idmember'=>$idmember,
      'jenis'=>'DP',
      'jumlah'=>$jumlah,
      'status'=>'menunggu',
      'metode'=>'online',
      'payment_ref'=>$ref,
      'invoice'=>$invoice !== '' ? $invoice : null,
      'confirmasi_id'=>null,
      'created_at'=>now(),
      'updated_at'=>now(),
    ]);

    $ttl = max(1, (int)env('MAYAR_INVOICE_TTL_HOURS', 24));
    $expiredAt = gmdate('Y-m-d\TH:i:s\Z', time() + $ttl * 3600);
    try {
      $resp = Http::withToken($apikey)->timeout(30)
        ->post(rtrim((string)env('MAYAR_BASE_URL', 'https://api.mayar.id/hl/v2'), '/') . '/invoices/create', [
          'name' => $mitra ? $mitra->nama : (string)($member->name ?? 'Mitra'),
          'email' => (string)($member->emaile ?? ''),
          'mobile' => $this->mayarMobile($member ? $member->hp : null),
          'description' => 'Pohon Asuh - DP Pesanan #' . $id . ($invoice !== '' ? ' (' . $invoice . ')' : ''),
          'expiredAt' => $expiredAt,
          'items' => [[
            'quantity' => 1,
            'rate' => (int)$jumlah,
            'description' => 'Uang Muka (DP) Pesanan Pohon #' . $id,
          ]],
          'extraData' => [
            'idpembayaran' => (string)$rowId,
            'jenis' => 'DP',
            'payment_ref' => $ref,
          ],
        ]);
    } catch (\Throwable $e) {
      DB::table('pembayaran')->where('id', $rowId)->update(['status'=>'gagal','updated_at'=>now()]);
      Log::error('bayardponline: gagal terhubung Mayar', ['error'=>$e->getMessage()]);
      return response()->json(['value'=>'502','pesan'=>'Gagal terhubung ke Mayar'], 502);
    }
    if (!$resp->successful()) {
      DB::table('pembayaran')->where('id', $rowId)->update(['status'=>'gagal','updated_at'=>now()]);
      return response()->json(['value'=>'502','pesan'=>'Mayar menolak pembuatan tagihan DP. Coba lagi.'], 502);
    }
    $data = $resp->json('data') ?? [];
    $link = $data['link'] ?? null;
    if (!$link) {
      DB::table('pembayaran')->where('id', $rowId)->update(['status'=>'gagal','updated_at'=>now()]);
      return response()->json(['value'=>'502','pesan'=>'Respons Mayar tidak memuat link'], 502);
    }
    DB::table('pembayaran')->where('id', $rowId)->update([
      'link_invoice' => $link,
      'idinvoice_mayar' => $data['id'] ?? null,
      'payment_ref' => $data['id'] ?? $ref,
      'updated_at' => now(),
    ]);
    return response()->json(['value'=>'200','id'=>$rowId,'link'=>$link,'pesan'=>'Tagihan DP dibuat']);
  }

  // Mitra mengajukan DP untuk pesanan — status awal "menunggu".
  public function ajukanDp(Request $request){
    $idmember = (int) $request->input('idmember');
    $id = (int) $request->input('id');
    $jumlah = (float) $request->input('jumlah');
    $bukti = trim((string)$request->input('bukti'));
    $invoice = trim((string)$request->input('invoice'));
    if (!$idmember || !$id || $jumlah <= 0 || $bukti === '') {
      return response()->json(['value'=>'400','pesan'=>'Pesanan, jumlah, dan bukti transfer wajib diisi'], 400);
    }
    $order = DB::table('mitra_pesanan')->where('id',$id)->where('idmember',$idmember)->first();
    if (!$order) return response()->json(['value'=>'404','pesan'=>'Pesanan tidak ditemukan'], 404);
    if ($order->status === 'dihapus') return response()->json(['value'=>'400','pesan'=>'Pesanan sudah dihapus'], 400);

    DB::table('pembayaran')->insert([
      'pesanan_id'=>$id,
      'mitra_id'=>$order->mitra_id,
      'idmember'=>$idmember,
      'jenis'=>'DP',
      'jumlah'=>$jumlah,
      'bukti'=>$bukti,
      'status'=>'menunggu',
      'invoice'=>$invoice !== '' ? $invoice : null,
      'created_at'=>now(),
      'updated_at'=>now(),
    ]);

    // Notifikasi ke semua admin (lonceng header).
    $mitra = Mitra::find($order->mitra_id);
    $isi = 'Pengajuan DP baru dari ' . ($mitra ? $mitra->nama : 'mitra') . ' sebesar Rp ' . number_format($jumlah, 0, ',', '.') . ' untuk pesanan #' . $id;
    foreach (Member::where('admin', 1)->get() as $admin) {
      $pesan = new Pesan();
      $pesan->idmember = $admin->id;
      $pesan->pesan = $isi;
      $pesan->pesan_en = 'New DP request for order #' . $id;
      $pesan->link = '/admin/verifikasi-dp';
      $pesan->status = 'noread';
      $pesan->save();
    }

    return response()->json(['value'=>'200','pesan'=>'DP diajukan, menunggu verifikasi admin']);
  }

  // Riwayat DP milik mitra.
  public function daftarDp(Request $request){
    $idmember = (int) $request->input('idmember');
    if (!$idmember) return response()->json(['value'=>'400','pesan'=>'idmember wajib'], 400);
    $rows = DB::table('pembayaran as p')
      ->leftJoin('mitra_pesanan as mp','mp.id','=','p.pesanan_id')
      ->leftJoin('program_mitra as pm','pm.id','=','mp.program_id')
      ->where('p.idmember',$idmember)
      ->select('p.*','pm.nama as program_nama')
      ->orderByDesc('p.id')
      ->get();
    return response()->json(['data'=>$rows]);
  }

  // Admin: semua DP untuk diverifikasi (butuh X-Admin-Key).
  public function daftarDpAdmin(Request $request){
    $k = env('ADMIN_API_KEY','');
    if ($k === '' || !hash_equals($k, (string) $request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $q = trim((string)$request->input('q', $request->query('q', '')));
    $query = DB::table('pembayaran as p')
      ->leftJoin('mitra_pesanan as mp','mp.id','=','p.pesanan_id')
      ->leftJoin('program_mitra as pm','pm.id','=','mp.program_id')
      ->leftJoin('mitra as m','m.id','=','p.mitra_id')
      ->select('p.*','pm.nama as program_nama','m.nama as mitra_nama');
    if ($q !== '') {
      $query->where(function ($w) use ($q) {
        $w->where('m.nama', 'like', "%{$q}%")
          ->orWhere('pm.nama', 'like', "%{$q}%")
          ->orWhere('p.invoice', 'like', "%{$q}%")
          ->orWhere('p.pesanan_id', 'like', "%{$q}%")
          ->orWhere('p.id', 'like', "%{$q}%");
      });
    }
    $rows = $query
      ->orderByRaw("FIELD(p.status,'menunggu','disetujui','ditolak')")
      ->orderByDesc('p.id')
      ->get();
    return response()->json(['data'=>$rows]);
  }

  // Admin: setujui / tolak DP (butuh X-Admin-Key).
  public function verifikasiDp(Request $request){
    $k = env('ADMIN_API_KEY','');
    if ($k === '' || !hash_equals($k, (string) $request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $id = (int) $request->input('id');
    $status = trim((string)$request->input('status'));
    $iduser = (int) $request->input('iduser');
    if (!$id || !in_array($status,['disetujui','ditolak'],true)) {
      return response()->json(['value'=>'400','pesan'=>'Data tidak valid'], 400);
    }
    $row = DB::table('pembayaran')->where('id',$id)->first();
    if (!$row) return response()->json(['value'=>'404','pesan'=>'Pembayaran tidak ditemukan'], 404);
    DB::table('pembayaran')->where('id',$id)->update([
      'status'=>$status,
      'verified_by'=>$iduser ?: null,
      'verified_at'=>now(),
      'updated_at'=>now(),
    ]);
    return response()->json(['value'=>'200','pesan'=>'DP '.($status==='disetujui'?'disetujui':'ditolak')]);
  }

  // ===== Perpanjangan program mitra =====
  // Mitra mengajukan perpanjangan masa program (butuh approval admin).
  public function ajukanPerpanjangan(Request $request){
    $idmember = (int) $request->input('idmember');
    $programId = (int) $request->input('program_id');
    $baru = trim((string) $request->input('tgl_selesai_baru'));
    $alasan = mb_substr(trim((string) $request->input('alasan')), 0, 500);
    if (!$idmember || !$programId || $baru === '') {
      return response()->json(['value'=>'400','pesan'=>'Program dan tanggal selesai baru wajib diisi'], 400);
    }
    $member = Member::find($idmember);
    if (!$member || !$member->mitra_id) return response()->json(['value'=>'404','pesan'=>'Akun bukan mitra'], 404);
    $p = ProgramMitra::where('id', $programId)->where('mitra_id', $member->mitra_id)->first();
    if (!$p) return response()->json(['value'=>'404','pesan'=>'Program tidak ditemukan'], 404);

    $cek = DB::table('perpanjangan_program')->where('program_id', $programId)->where('status', 'menunggu')->exists();
    if ($cek) return response()->json(['value'=>'409','pesan'=>'Masih ada pengajuan perpanjangan yang menunggu'], 409);

    $lama = $p->tgl_selesai ? date('Y-m-d', strtotime((string)$p->tgl_selesai)) : null;
    if ($lama && strtotime($baru) <= strtotime($lama)) {
      return response()->json(['value'=>'400','pesan'=>'Tanggal selesai baru harus setelah tanggal selesai saat ini'], 400);
    }

    DB::table('perpanjangan_program')->insert([
      'program_id'=>$programId,
      'mitra_id'=>$member->mitra_id,
      'idmember'=>$idmember,
      'tgl_selesai_lama'=>$lama,
      'tgl_selesai_baru'=>$baru,
      'alasan'=>$alasan ?: null,
      'status'=>'menunggu',
      'created_at'=>now(),
      'updated_at'=>now(),
    ]);

    $mitra = Mitra::find($member->mitra_id);
    $isi = 'Pengajuan perpanjangan program "' . $p->nama . '" dari ' . ($mitra ? $mitra->nama : 'mitra') . ' — menunggu persetujuan.';
    foreach (Member::where('admin', 1)->get() as $admin) {
      $pesan = new Pesan();
      $pesan->idmember = $admin->id;
      $pesan->pesan = $isi;
      $pesan->pesan_en = 'Program extension request: ' . $p->nama;
      $pesan->link = '/admin/perpanjangan';
      $pesan->status = 'noread';
      $pesan->save();
    }

    return response()->json(['value'=>'200','pesan'=>'Pengajuan perpanjangan dikirim, menunggu admin']);
  }

  public function daftarPerpanjanganMitra(Request $request){
    $idmember = (int) $request->input('idmember');
    if (!$idmember) return response()->json(['value'=>'400','pesan'=>'idmember wajib'], 400);
    $rows = DB::table('perpanjangan_program as pp')
      ->leftJoin('program_mitra as pm','pm.id','=','pp.program_id')
      ->where('pp.idmember',$idmember)
      ->select('pp.*','pm.nama as program_nama')
      ->orderByDesc('pp.id')->get();
    return response()->json(['data'=>$rows]);
  }

  public function daftarPerpanjanganAdmin(Request $request){
    $k = env('ADMIN_API_KEY','');
    if ($k === '' || !hash_equals($k, (string) $request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $rows = DB::table('perpanjangan_program as pp')
      ->leftJoin('program_mitra as pm','pm.id','=','pp.program_id')
      ->leftJoin('mitra as m','m.id','=','pp.mitra_id')
      ->select('pp.*','pm.nama as program_nama','m.nama as mitra_nama')
      ->orderByRaw("FIELD(pp.status,'menunggu','disetujui','ditolak')")
      ->orderByDesc('pp.id')->get();
    return response()->json(['data'=>$rows]);
  }

  public function verifikasiPerpanjangan(Request $request){
    $k = env('ADMIN_API_KEY','');
    if ($k === '' || !hash_equals($k, (string) $request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $id = (int) $request->input('id');
    $status = trim((string) $request->input('status'));
    $iduser = (int) $request->input('iduser');
    if (!$id || !in_array($status,['disetujui','ditolak'],true)) {
      return response()->json(['value'=>'400','pesan'=>'Data tidak valid'], 400);
    }
    $row = DB::table('perpanjangan_program')->where('id',$id)->first();
    if (!$row) return response()->json(['value'=>'404','pesan'=>'Pengajuan tidak ditemukan'], 404);
    if ($row->status !== 'menunggu') return response()->json(['value'=>'400','pesan'=>'Pengajuan sudah diproses'], 400);

    DB::beginTransaction();
    try {
      if ($status === 'disetujui') {
        $p = ProgramMitra::find($row->program_id);
        if ($p) {
          $p->tgl_selesai = $row->tgl_selesai_baru;
          $p->durasi = $this->hitungDurasi($p->tgl_mulai, $row->tgl_selesai_baru);
          $p->save();
        }
      }
      DB::table('perpanjangan_program')->where('id',$id)->update([
        'status'=>$status,
        'verified_by'=>$iduser ?: null,
        'verified_at'=>now(),
        'updated_at'=>now(),
      ]);
      DB::commit();
    } catch (\Throwable $e) {
      DB::rollBack();
      return response()->json(['value'=>'500','pesan'=>'Gagal memproses perpanjangan'], 500);
    }
    return response()->json(['value'=>'200','pesan'=>'Perpanjangan '.($status==='disetujui'?'disetujui':'ditolak')]);
  }

  // Durasi "N bulan N hari" dari dua tanggal (Y-m-d).
  private function hitungDurasi($mulai, $selesai){
    if (!$mulai || !$selesai) return null;
    $a = \Carbon\Carbon::parse((string)$mulai)->startOfDay();
    $b = \Carbon\Carbon::parse((string)$selesai)->startOfDay();
    $months = $a->diffInMonths($b);
    $tmp = (clone $a)->addMonths($months);
    $days = $tmp->diffInDays($b);
    if ($months > 0 && $days > 0) return "{$months} bulan {$days} hari";
    if ($months > 0) return "{$months} bulan";
    return "{$days} hari";
  }

  public function mitrariwayatpesanan(Request $request){
    $idMember = (int) $request->input('idmember');
    $m = Member::find($idMember);
    if (!$m || !(int)($m->mitra_id ?? 0)) {
      return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
    }
    $mitraId = (int) $m->mitra_id;

    $q = trim((string)$request->input('q', ''));
    $status = strtolower(trim((string)$request->input('status', 'semua')));
    $page = max(1, (int)$request->input('page', 1));
    $perPage = min(50, max(5, (int)$request->input('per_page', 10)));

    $base = DB::table('mitra_pesanan')->where('mitra_id', $mitraId);
    $summary = [
      'pending' => (clone $base)->where('status', 'pending')->count(),
      'approved' => (clone $base)->where('status', 'approved')->count(),
      'rejected' => (clone $base)->where('status', 'rejected')->count(),
      'cancelled' => (clone $base)->where('status', 'cancelled')->count(),
      'dihapus' => (clone $base)->where('status', 'dihapus')->count(),
    ];
    $summary['all'] = $summary['pending'] + $summary['approved'] + $summary['rejected'];

    $query = DB::table('mitra_pesanan as p')
      ->leftJoin('program_mitra as pm', 'pm.id', '=', 'p.program_id')
      ->where('p.mitra_id', $mitraId)
      ->where('p.status', '!=', 'dihapus');

    if (in_array($status, ['pending', 'approved', 'rejected', 'cancelled', 'dihapus'], true)) {
      $query->where('p.status', $status);
    }
    if ($q !== '') {
      $query->where(function ($w) use ($q) {
        $w->where('p.desa', 'like', "%{$q}%")
          ->orWhere('p.catatan', 'like', "%{$q}%")
          ->orWhere('pm.nama', 'like', "%{$q}%");
      });
    }

    $total = (clone $query)->count();
    $rows = $query->select('p.*', 'pm.nama as program_nama')
      ->orderByDesc('p.id')
      ->forPage($page, $perPage)
      ->get();
    foreach ($rows as $r) {
      $r->trees = $this->loadPesananTrees($r);
      $r->tree_count = count($r->trees);
      $dp = DB::table('pembayaran')->where('pesanan_id', $r->id)->where('jenis', 'DP')->orderByDesc('id')->first();
      $r->dp_status = $dp ? $dp->status : null;
      $r->dp_jumlah = $dp ? (float) $dp->jumlah : null;
      $adoptedCodes = DB::table('data_adopsi as a')
        ->join('mitra_hold_request as h', 'h.idpohon', '=', 'a.idpohon')
        ->where('h.idpesanan', $r->id)
        ->where('a.mitra_id', $r->mitra_id)
        ->distinct()
        ->pluck('a.idpohon')
        ->all();
      $r->adopted_count = count($adoptedCodes);
      $r->adopted_codes = $adoptedCodes;
    }

    return response()->json(['data' => $rows, 'total' => $total, 'summary' => $summary, 'page' => $page, 'per_page' => $perPage]);
  }

  // Admin: detail satu pesanan mitra (termasuk pohon yang dipesan/dialokasikan)
  public function mitradetailpesanan(Request $request){
    $k = env('ADMIN_API_KEY', '');
    if ($k === '' || !hash_equals($k, (string)$request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $id = (int)$request->input('id');
    if (!$id) return response()->json(['value'=>'400','pesan'=>'id wajib'], 400);

    $r = DB::table('mitra_pesanan as p')
      ->join('mitra as m', 'm.id', '=', 'p.mitra_id')
      ->join('member as u', 'u.id', '=', 'p.idmember')
      ->leftJoin('program_mitra as pm', 'pm.id', '=', 'p.program_id')
      ->leftJoin('member as a', 'a.id', '=', 'p.approved_by')
      ->select('p.*', 'm.nama as mitra_nama', 'm.slug as mitra_slug',
        'u.name as member_nama', 'u.emaile as member_email', 'pm.nama as program_nama', 'a.name as approved_by_name')
      ->where('p.id', $id)
      ->first();

    if (!$r) return response()->json(['value'=>'404','pesan'=>'Pesanan tidak ditemukan'], 404);

    $trees = $this->loadPesananTrees($r);
    return response()->json(['data' => $r, 'trees' => $trees]);
  }

  // Mitra: daftar tagihan adopsi mitra (per simpan) untuk ditampilkan di halaman Tagihan Saya
  public function mitramyinvoice(Request $request){
    $this->kedaluwarsaPembayaran();
    $idMember = (int) $request->input('idmember');
    $m = Member::find($idMember);
    if (!$m || !(int)($m->mitra_id ?? 0)) {
      return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
    }
    $mitraId = (int) $m->mitra_id;
    $mitra = Mitra::find($mitraId);
    $mitraName = $mitra ? (string)$mitra->nama : (string)$m->name;

    $rows = DB::table('confirmation')
      ->where('methode', 'Mitra')
      ->where('name', $mitraName)
      ->orderByDesc('id')
      ->get();

    $items = [];
    foreach ($rows as $r) {
      $status = (string)$r->confirmation;   // yes | no | cancel
      // hitung pohon UNIK dari data_adopsi (1 pohon bisa >1 pengadopsi)
      $jmlUnik = (int) DB::table('data_adopsi')
        ->where('invoice', $r->invoice)
        ->selectRaw('COUNT(DISTINCT idpohon) AS c')
        ->value('c');
      if ($jmlUnik <= 0) $jmlUnik = (int)$r->jml_pohon;
      $programNama = DB::table('data_adopsi as a')
        ->leftJoin('program_mitra as pm', 'pm.id', '=', 'a.program_id')
        ->where('a.invoice', $r->invoice)
        ->value('pm.nama');
      $items[] = [
        'id' => (int)$r->id,
        'invoice' => (string)$r->invoice,
        'tgl' => (string)$r->tanggal,
        'jml_pohon' => $jmlUnik,
        'price' => (int)$r->price,
        'status' => $status,
        'paid' => $status === 'yes',
        'expired' => $status === 'cancel',
        'link_invoice' => isset($r->link_invoice) ? (string)$r->link_invoice : '',
        'bukti' => isset($r->foto) ? (string)$r->foto : '',
        'created_at' => isset($r->created_at) && $r->created_at ? \Illuminate\Support\Carbon::parse($r->created_at)->toDateString() : null,
        'program_nama' => $programNama ? (string)$programNama : null,
      ];
    }

    $totalPohon = array_sum(array_column($items, 'jml_pohon'));
    $totalAll = array_sum(array_column($items, 'price'));
    $lunas = array_sum(array_map(fn($i) => $i['paid'] ? $i['price'] : 0, $items));
    $belum = array_sum(array_map(fn($i) => $i['status'] === 'no' ? $i['price'] : 0, $items));
    $expired = array_sum(array_map(fn($i) => $i['expired'] ? $i['price'] : 0, $items));

    return response()->json([
      'value' => '200',
      'member' => ['id' => $m->id, 'name' => $m->name, 'mitra' => $mitraName],
      'summary' => ['total_invoice' => count($items), 'total_pohon' => $totalPohon, 'total' => $totalAll, 'lunas' => $lunas, 'belum' => $belum, 'expired' => $expired],
      'data' => $items,
    ]);
  }

  // Mitra: input data pengadopsi SENDIRI (tanpa admin-key). Mitra selalu diambil dari member — tidak bisa pilih mitra lain.
  public function inputadopsimitraself(Request $request){
    $idMember = (int) $request->input('idmember');
    $m = Member::find($idMember);
    if (!$m || !(int)($m->mitra_id ?? 0)) {
      return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
    }
    $mitra = Mitra::find((int) $m->mitra_id);
    if (!$mitra) {
      return response()->json(['value'=>'404','pesan'=>'Mitra tidak ditemukan'], 404);
    }
    $mitraId = $mitra->id;
    $this->bukaBekuKedaluwarsa();
    $programId = $request->input('program_id') ? (int)$request->input('program_id') : null;
    $itemsRaw = $request->input('items');
    $items = is_string($itemsRaw) ? json_decode($itemsRaw, true) : $itemsRaw;
    if (!is_array($items) || count($items) === 0) {
      return response()->json(['value'=>'400','pesan'=>'Daftar adopsi kosong'], 400);
    }
    $today = date('Y-m-d');
    $valid = []; $errors = [];
    foreach ($items as $it) {
      $kode = strtoupper(trim((string)($it['idpohon'] ?? '')));
      $nama = mb_substr(trim((string)($it['nama'] ?? '')), 0, 255);
      $dur = max(1, min(10, (int)($it['dur'] ?? 1)));
      $tglAdopt = trim((string)($it['tgl_adopt'] ?? ''));
      if ($tglAdopt === '') $tglAdopt = $today;
      $memo = mb_substr(trim((string)($it['memo'] ?? '')), 0, 255);
      if ($kode === '' || $nama === '') { $errors[] = ['idpohon'=>$kode,'pesan'=>'Kode/nama wajib']; continue; }
      $p = Pohon::where('idpohon', $kode)->first();
      if (!$p) { $errors[] = ['idpohon'=>$kode,'pesan'=>'Pohon tidak ditemukan']; continue; }
      // Pohon di form berasal dari hold approved mitra — kolom data_pohon.mitra_id
      // bisa saja masih kosong, jadi validasi juga menerima kepemilikan via hold.
      $punyaHold = DB::table('mitra_hold_request')
        ->where('idpohon', $kode)
        ->where('mitra_id', $mitraId)
        ->where('status', 'approved')
        ->exists();
      if ((int)($p->mitra_id ?? 0) !== $mitraId && !$punyaHold) { $errors[] = ['idpohon'=>$kode,'pesan'=>'Pohon bukan milik Anda']; continue; }
      if ($p->adopted === 'adopted') { $errors[] = ['idpohon'=>$kode,'pesan'=>'Pohon sudah diadopsi']; continue; }
      $email = mb_substr(strtolower(trim((string)($it['email'] ?? ''))), 0, 150);
      if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = ['idpohon'=>$kode,'pesan'=>'Email pengadopsi wajib diisi & format valid']; continue;
      }
      $valid[] = ['pohon'=>$p,'nama'=>$nama,'dur'=>$dur,'tgl_adopt'=>$tglAdopt,'memo'=>$memo,'email'=>$email];
    }
    if (count($valid) === 0) {
      return response()->json(['value'=>'409','pesan'=>'Tidak ada adopsi valid','errors'=>$errors], 409);
    }

    // Hitung total harga: Σ (harga_pohon × durasi)
    $total = 0;
    foreach ($valid as $v) $total += ((int)($v['pohon']->harga ?? 0)) * $v['dur'];

    DB::beginTransaction();
    try {
      $invoice = $this->buatInvoiceAcak();
      $konf = new Confirmasi();
      $konf->invoice = $invoice;
      $konf->tgl_pesan = $today;
      $konf->idpengasuh = (int) $m->id;   // mitra sendiri = pembayar
      $konf->name = $mitra->nama;
      $konf->email = (string)($m->emaile ?? '');
      $konf->methode = 'Mitra';
      $konf->cur = 'IDR';
      $konf->price = $total;
      $konf->tanggal = $today;
      $konf->jml_pohon = count(array_unique(array_map(fn($v) => $v['pohon']->idpohon, $valid))); // pohon unik, bukan jumlah pengadopsi
      $konf->confirmation = 'no'; // menunggu verifikasi + pembayaran oleh mitra
      $konf->confirmationBy = null;
      $konf->foto = null;
      $konf->save();
      foreach ($valid as $v) {
        $p = $v['pohon'];
        $adopsi = new Dataadopsi();
        $adopsi->idpohon = $p->idpohon;
        $adopsi->desa = $p->desa;
        $adopsi->pengasuh = 0;
        $adopsi->nama = $v['nama'];
        $adopsi->email = $v['email'] ?? null;
        $adopsi->price = ((int)($p->harga ?? 0)) * $v['dur'];
        $adopsi->cur = 'IDR';
        $adopsi->methode = 'Transfer';
        $adopsi->tgl_adopt = $v['tgl_adopt'];
        $adopsi->gfrom = 0;
        $adopsi->certnum = ''; // BELUM terbutang — terbit setelah verifikasi admin
        $adopsi->memo = $v['memo'];
        $adopsi->admin = 1;
        $adopsi->proses = 1;
        $adopsi->invoice = $invoice;
        $adopsi->dur = $v['dur'];
        $adopsi->mitra_id = $mitraId;
        $adopsi->program_id = $programId;
        $holdSekarang = DB::table('mitra_hold_request')
          ->where('idpohon', $p->idpohon)
          ->where('mitra_id', $mitraId)
          ->where('status', 'approved')
          ->orderByDesc('id')
          ->first();
        $adopsi->pesanan_id = $holdSekarang ? $holdSekarang->idpesanan : null;
        $adopsi->tgl_exp = date('Y-m-d', strtotime('+'.$v['dur'].' year', strtotime($v['tgl_adopt'])));
        $adopsi->save();
        // Tandai pohon sebagai dipesan mitra (sama seperti alur admin).
        $p->adopted = 'reserved';
        $p->mitra_id = $mitraId;
        $p->reserved_name = $mitra->nama;
        $p->reserved_at = now();
        $p->tgl_pesan = $today;
        $p->update();
      }
      // Sisa pohon pada pesanan asal = jumlah - jumlah_teradopsi.
      $perOrder = [];
      foreach ($valid as $v) {
        $hold = DB::table('mitra_hold_request')
          ->where('idpohon', $v['pohon']->idpohon)
          ->where('mitra_id', $mitraId)
          ->where('status', 'approved')
          ->orderByDesc('id')
          ->first();
        if ($hold && $hold->idpesanan) {
          $pid = (int) $hold->idpesanan;
          $perOrder[$pid] = ($perOrder[$pid] ?? 0) + 1;
        }
      }
      $this->hitungUlangTeradopsi(array_keys($perOrder));
      DB::commit();
    } catch (\Throwable $e) {
      DB::rollBack();
      Log::error('inputadopsimitraself gagal: '.$e->getMessage());
      return response()->json(['value'=>'500','pesan'=>'Gagal mencatat adopsi: '.$e->getMessage()], 500);
    }
    return response()->json(['value'=>'200','invoice'=>$invoice,'jumlah'=>count($valid),'dilewati'=>count($errors),'errors'=>$errors,'pesan'=>count($valid).' pengadopsi dicatat — menunggu verifikasi admin untuk terbit sertifikat.']);
  }

  // Admin: daftar adopsi mitra menunggu verifikasi (grouped per invoice)
  public function adosimitrapending(Request $request){
    $k = env('ADMIN_API_KEY', '');
    if ($k === '' || !hash_equals($k, (string)$request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $q = trim((string)$request->input('q', ''));
    $onlyBukti = (string)$request->input('bukti', '') === '1';
    $data = [];
    $totalPohon = 0;
    $host = $request->getSchemeAndHttpHost();
    $baseUrl = preg_replace('#/index\.php$#', '', $host);
    // Menu "Bukti Transfer Mitra" (bukti=1) menampilkan SEMUA invoice mitra
    // yang punya bukti — termasuk yang sudah diverifikasi (status lunas) atau
    // kadaluarsa. Verifikasi Adopsi Mitra hanya menampilkan yang menunggu.
    $confirms = Confirmasi::where('methode', 'Mitra');
    if (!$onlyBukti) $confirms = $confirms->where('confirmation', 'no');
    $confirms = $confirms->orderByDesc('id')->limit(200)->get();
    foreach ($confirms as $c) {
      if ($onlyBukti && !$c->foto) continue; // bukti=1 → hanya yang ada bukti
      $adopsi = DataAdopsi::where('invoice', $c->invoice)->orderBy('id')->get()->map(fn($a) => [
        'id' => $a->id, 'nama' => $a->nama, 'email' => $a->email, 'idpohon' => $a->idpohon, 'desa' => $a->desa,
        'dur' => $a->dur, 'tgl_adopt' => $a->tgl_adopt ?? null, 'memo' => $a->memo, 'program_id' => $a->program_id,
      ])->all();
      if ($q !== '') {
        $needle = strtolower($q);
        $hay = strtolower(($c->name ?? '') . ' ' . $c->invoice . ' ' . implode(' ', array_column($adopsi, 'nama')));
        if (mb_stripos($hay, $needle) === false) continue;
      }
      $totalPohon += count($adopsi);
      $data[] = [
        'confirmasi_id' => $c->id,
        'invoice' => $c->invoice,
        'mitra' => $c->name,
        'tgl' => optional($c->created_at)->toDateString(),
        'jumlah' => count($adopsi),
        'adopsi' => $adopsi,
        'bukti' => $c->foto ? $baseUrl . '/upload/slider/' . $c->foto : '',
        'price' => (int)$c->price,
        'status' => (string)$c->confirmation,
      ];
    }
    return response()->json(['data' => $data, 'total_invoice' => count($data), 'total_pohon' => $totalPohon]);
  }

  // Admin: verifikasi 1 invoice adopsi mitra → sertifikat terbit
  public function verifikasiadopsimitra(Request $request){
    $k = env('ADMIN_API_KEY', '');
    if ($k === '' || !hash_equals($k, (string)$request->header('X-Admin-Key',''))) {
      return response()->json(['value'=>'403','pesan'=>'Forbidden'], 403);
    }
    $invoice = trim((string)$request->input('invoice'));
    if ($invoice === '') return response()->json(['value'=>'400','pesan'=>'invoice wajib'], 400);
    $c = Confirmasi::where('invoice', $invoice)->where('methode', 'Mitra')->where('confirmation', 'no')->first();
    if (!$c) return response()->json(['value'=>'404','pesan'=>'Order tidak ditemukan / sudah diverifikasi'], 404);
    $c->confirmation = 'yes';
    $c->confirmationBy = (int)$request->input('iduser', 0);
    $c->save();
    $this->isiCertnum($invoice); // terbitkan nomor sertifikat + notif mitra
    return response()->json(['value'=>'200','pesan'=>'Adopsi mitra diverifikasi — sertifikat terbit.']);
  }

  // Mitra: daftar pohon dalam program milik mitra (dipesan/sudah diadopsi)
  public function pohonbyprogram(Request $request){
    $idmember = (int) $request->input('idmember');
    $m = Member::find($idmember);
    if (!$m) {
      return response()->json(['value'=>'403','pesan'=>'Akun tidak ditemukan'], 403);
    }
    // Mitra: pohon miliknya sendiri. Admin (admin>=1): cukup pass mitra_id.
    $forced = $m->admin >= 1 ? (int) $request->input('mitra_id', 0) : 0;
    if ($forced > 0 && $m->admin >= 1) {
      $mitra = Mitra::find($forced);
      if (!$mitra) return response()->json(['value'=>'404','pesan'=>'Mitra tidak ditemukan'], 404);
      $mitraId = $forced;
    } else {
      if (!(int)($m->mitra_id ?? 0)) {
        return response()->json(['value'=>'403','pesan'=>'Akun bukan mitra'], 403);
      }
      $mitraId = (int) $m->mitra_id;
    }
    $programId = (int) $request->input('program_id');

    // Validasi program milik mitra
    if ($programId > 0) {
      $owned = ProgramMitra::where('id', $programId)->where('mitra_id', $mitraId)->exists();
      if (!$owned) return response()->json(['value'=>'404','pesan'=>'Program tidak ditemukan'], 404);
    } else {
      $programId = null;
    }

    // Pohon masih dipesan (hold approved, belum diadopsi) + pohon sudah diadopsi untuk program ini
    $held = DB::table('mitra_hold_request as h')
      ->join('data_pohon as p', 'p.idpohon', '=', 'h.idpohon')
      ->where('h.mitra_id', $mitraId)
      ->where('h.status', 'approved');
    if ($programId !== null) $held->where('h.program_id', $programId);
    $heldRows = $held->select('p.*', DB::raw("'reserved' as status_adopsi"))->get();

    $adopted = DB::table('data_adopsi as a')
      ->join('data_pohon as p', 'p.idpohon', '=', 'a.idpohon')
      ->where('a.mitra_id', $mitraId);
    if ($programId !== null) $adopted->where('a.program_id', $programId);
    $adoptedRows = $adopted->select('p.*', DB::raw("'adopted' as status_adopsi"))->get();

    $map = [];
    foreach ($adoptedRows as $t) {
      $map[(string)$t->idpohon] = [
        'idpohon' => (string)$t->idpohon,
        'localName' => (string)$t->localname,
        'species' => $t->species ? (string)$t->species : null,
        'desa' => (string)$t->desa,
        'diameterCm' => $t->diameter !== null ? (float)$t->diameter : null,
        'heightM' => $t->tinggi !== null ? (float)$t->tinggi : null,
        'photoUrl' => $t->foto_pohon ? (string)$t->foto_pohon : null,
        'photoUrl' => $t->foto_pohon ? (string)$t->foto_pohon : null,
        'harga' => $t->harga ? (int) $t->harga : null,
        'status' => 'adopted',
      ];
    }
    foreach ($heldRows as $t) {
      $key = (string)$t->idpohon;
      if (isset($map[$key])) continue; // sudah tercatat diadopsi
      $map[$key] = [
        'idpohon' => (string)$t->idpohon,
        'localName' => (string)$t->localname,
        'species' => $t->species ? (string)$t->species : null,
        'desa' => (string)$t->desa,
        'diameterCm' => $t->diameter !== null ? (float)$t->diameter : null,
        'heightM' => $t->tinggi !== null ? (float)$t->tinggi : null,
        'photoUrl' => $t->foto_pohon ? (string)$t->foto_pohon : null,
        'harga' => $t->harga ? (int) $t->harga : null,
        'status' => 'reserved',
      ];
    }

    $items = array_values($map);
    $dipesan = count(array_filter($items, fn($t) => $t['status'] === 'reserved'));
    $diadopsi = count($items) - $dipesan;

    return response()->json([
      'data' => $items,
      'summary' => ['total' => count($items), 'reserved' => $dipesan, 'adopted' => $diadopsi],
    ]);
  }

}
