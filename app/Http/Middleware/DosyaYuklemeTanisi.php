<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Livewire'ın geçici dosya yükleme ucunu bekçiliyor.
 *
 * NEDEN VAR: Livewire yüklenen dosyayı diske yazarken Laravel'in
 * `putFileAs` çağrısını kullanıyor. Diskin `throw` ayarı false olduğu için
 * (config/filesystems.php — Laravel'in kendi varsayılanı) yazma başarısız
 * olursa istisna fırlamıyor, sadece `false` dönüyor. Livewire bu `false`
 * değerini boş bir yola çeviriyor, tarayıcıya "livewire-file:" diye
 * gönderiyor ve HTTP 200 ile "başarılı" cevap veriyor.
 *
 * Patlama BİR SONRAKİ istekte oluyor: tarayıcı boş adı geri yolluyor,
 * Livewire onu "livewire-tmp/livewire-tmp" diye çözümlüyor ve ekrana
 * sebeple hiç ilgisi olmayan şu hata düşüyor:
 *
 *     League\Flysystem\UnableToRetrieveMetadata
 *     Unable to retrieve the file_size for file at location:
 *     livewire-tmp/livewire-tmp.
 *
 * Bu ara katman hatayı olay yerinde yakalar ve gerçek sebebi söyler.
 */
final class DosyaYuklemeTanisi
{
    /**
     * Linux dosya adı sınırı. Livewire geçici dosyayı
     * `30 karakter rastgele + "-meta" + base64(orijinal ad) + "-" + uzantı`
     * biçiminde adlandırıyor; base64 adı yaklaşık üçte bir büyüttüğü için
     * ~158 karakterlik bir orijinal ad bu sınırı aşmaya yetiyor.
     */
    private const AD_SINIRI = 255;

    public function handle(Request $request, Closure $next): Response
    {
        if ($sorun = $this->istekSorunu($request)) {
            return $this->hata($sorun);
        }

        if ($sorun = $this->adSorunu($request)) {
            return $this->hata($sorun);
        }

        $response = $next($request);

        if ($sorun = $this->cevapSorunu($response)) {
            return $this->hata($sorun);
        }

        return $response;
    }

    /**
     * Dosya sunucuya hiç ulaşmamışsa sebebini söyle.
     *
     * PHP, gövde post_max_size'ı aştığında $_FILES'ı tamamen boşaltır.
     * Laravel'in ValidatePostSize'ı bunu normalde 413 ile yakalar, ama
     * post_max_size=0 (sınırsız) olan ya da gövdeyi bir güvenlik modülü
     * kırpan sunucularda istek buraya boş gelir.
     */
    private function istekSorunu(Request $request): ?string
    {
        if (filled($request->allFiles())) {
            return null;
        }

        $gonderilen = (int) $request->server('CONTENT_LENGTH', 0);

        if ($gonderilen <= 0) {
            return 'Yükleme isteğinde dosya yok.';
        }

        return sprintf(
            'Dosya sunucuya ulaşmadı: %s gönderildi ama PHP hiç dosya almadı. '.
            'Sunucudaki upload_max_filesize (%s) ve post_max_size (%s) '.
            'değerlerini kontrol edin.',
            $this->okunur($gonderilen),
            ini_get('upload_max_filesize') ?: 'bilinmiyor',
            ini_get('post_max_size') ?: 'bilinmiyor',
        );
    }

    /**
     * Dosya adı, diske yazılamayacak kadar uzunsa yüklemeyi baştan reddet.
     *
     * Aksi hâlde yazma "File name too long" ile başarısız oluyor, Livewire
     * bunu yutuyor ve kullanıcı sebebi hiç öğrenemiyor.
     */
    private function adSorunu(Request $request): ?string
    {
        foreach ($request->allFiles() as $dosyalar) {
            foreach (is_array($dosyalar) ? $dosyalar : [$dosyalar] as $dosya) {
                $gecici = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded($dosya);

                if (strlen($gecici) <= self::AD_SINIRI) {
                    continue;
                }

                $ad = $dosya->getClientOriginalName();

                // Ne kadar kısaltması gerektiğini söyle; "çok uzun" tek
                // başına kullanıcıya iş görmüyor.
                $fazla = (int) ceil((strlen($gecici) - self::AD_SINIRI) * 3 / 4);

                return sprintf(
                    'Dosya adı çok uzun: "%s…" (%d karakter). Sunucu bu adla '.
                    'kaydedemiyor. Adı en az %d karakter kısaltıp tekrar yükleyin.',
                    mb_substr($ad, 0, 40),
                    mb_strlen($ad),
                    $fazla,
                );
            }
        }

        return null;
    }

    /**
     * Livewire boş yol döndürdüyse diske yazma sessizce başarısız olmuştur.
     */
    private function cevapSorunu(Response $response): ?string
    {
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return null;
        }

        $paths = $response->getData(true)['paths'] ?? null;

        if (! is_array($paths) || blank($paths)) {
            return 'Sunucu yüklenen dosya için adres üretemedi.'.$this->dizinDurumu();
        }

        foreach ($paths as $path) {
            if (blank($path)) {
                return 'Dosya geçici klasöre yazılamadı.'.$this->dizinDurumu();
            }
        }

        return null;
    }

    /**
     * Geçici klasörün gerçekte yazılabilir olup olmadığını ölçer.
     * Tahmin yerine sunucunun kendi cevabını verir.
     */
    private function dizinDurumu(): string
    {
        $disk = FileUploadConfiguration::disk();
        $dizin = FileUploadConfiguration::directory();

        try {
            $kok = Storage::disk($disk)->path($dizin);
        } catch (\Throwable) {
            $kok = '(yol çözümlenemedi)';
        }

        $durum = match (true) {
            ! is_dir($kok) => 'klasör yok ve oluşturulamadı',
            ! is_writable($kok) => 'klasör var ama yazma izni yok',
            default => 'klasör yazılabilir görünüyor — disk kotası, dosya '.
                'sayısı sınırı ya da dosya adı uzunluğu olabilir',
        };

        $mesaj = sprintf(' Disk "%s", klasör "%s": %s.', $disk, $kok, $durum);

        Log::error('Livewire geçici dosya yükleme başarısız.'.$mesaj);

        return $mesaj;
    }

    /**
     * Cevabı Laravel'in doğrulama hatası biçiminde döndür.
     *
     * ZORUNLU: Livewire'ın `_uploadErrored`'ı gövdeyi okurken doğrudan
     * `json_decode($govde, true)['errors']` yapıyor (WithFileUploads.php:82).
     * Düz bir `{"message": ...}` dönersek orada `Undefined array key
     * "errors"` ile patlıyor ve kullanıcı yazdığımız açıklamayı hiç
     * göremiyor — yükleme kutusu "Yükleniyor"da asılı kalıyor.
     *
     * Anahtar `files.0` olmalı: Livewire tek dosyada `files.0`, çoklu
     * yüklemede `files` bölümünü alan adıyla değiştiriyor; bu anahtar
     * ikisinde de doğru yere bağlanıyor.
     */
    private function hata(string $mesaj): JsonResponse
    {
        return response()->json([
            'message' => $mesaj,
            'errors' => ['files.0' => [$mesaj]],
        ], 422);
    }

    private function okunur(int $bayt): string
    {
        return $bayt >= 1048576
            ? round($bayt / 1048576, 1).' MB'
            : round($bayt / 1024).' KB';
    }
}
