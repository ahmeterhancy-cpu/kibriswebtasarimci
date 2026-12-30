<?php

namespace Tests\Feature;

use App\Http\Middleware\DosyaYuklemeTanisi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Canlıda panelden görsel yüklerken çıkan 500'ün korumaları.
 *
 * Yaşanan hata:
 *     League\Flysystem\UnableToRetrieveMetadata
 *     Unable to retrieve the file_size for file at location
 *     livewire-tmp/livewire-tmp
 *
 * Zinciri şu: Livewire yüklenen dosyayı diske yazarken `putFileAs`
 * kullanıyor; disk `throw => false` olduğu için yazma başarısız olunca
 * istisna değil `false` dönüyor. Livewire bunu boş bir yola çevirip
 * tarayıcıya HTTP 200 ile "başarılı" diyor. Patlama BİR SONRAKİ istekte,
 * sebebiyle hiç ilgisi görünmeyen bir Flysystem hatası olarak oluyor.
 *
 * Buradaki testler hem o sessiz başarısızlığın yakalandığını hem de
 * geçici yüklemelerin web'den okunamayan diske gittiğini doğruluyor.
 */
class DosyaYuklemeTest extends TestCase
{
    public function test_gecici_yuklemeler_web_den_okunamayan_diske_gider(): void
    {
        // 'public' diski storage/app/public'e yazar ve oradan /storage
        // sembolik bağıyla herkese açıktır. Geçici yüklemeler oraya
        // düşerse yüklenen her dosya 24 saat boyunca dışarıdan erişilebilir.
        $this->assertSame('local', config('livewire.temporary_file_upload.disk'));

        $kok = config('filesystems.disks.local.root');

        $this->assertStringNotContainsString(
            'app'.DIRECTORY_SEPARATOR.'public',
            $kok,
            'Geçici yükleme diski herkese açık klasöre bakıyor.',
        );
    }

    public function test_yukleme_siniri_panelin_izin_verdigi_boyutu_karsilar(): void
    {
        // Panelde en büyük alan 4 MB (FileUpload::maxSize(4096)). Sunucu
        // tarafı kural bundan küçük olursa tarayıcı kabul ettiği dosyayı
        // sunucu reddeder ve kullanıcı sebebini göremez.
        $kurallar = config('livewire.temporary_file_upload.rules');

        $this->assertContains('max:8192', $kurallar);
    }

    public function test_dosya_ulasmadiginda_sebebi_soyleyen_hata_doner(): void
    {
        $istek = Request::create('/livewire/upload-file', 'POST');
        $istek->server->set('CONTENT_LENGTH', 20 * 1024 * 1024);

        $cevap = (new DosyaYuklemeTanisi)->handle(
            $istek,
            fn () => new JsonResponse(['paths' => []]),
        );

        $this->assertSame(422, $cevap->getStatusCode());
        $this->assertStringContainsString('upload_max_filesize', $cevap->getData(true)['message']);
        $this->assertStringContainsString('20 MB', $cevap->getData(true)['message']);
    }

    public function test_diske_yazilamadiginda_sessizce_basarili_donmez(): void
    {
        $istek = $this->dosyaliIstek();

        // Livewire'ın sessiz başarısızlıkta ürettiği cevap birebir bu.
        $cevap = (new DosyaYuklemeTanisi)->handle(
            $istek,
            fn () => new JsonResponse(['paths' => ['']]),
        );

        $this->assertSame(422, $cevap->getStatusCode());
        $mesaj = $cevap->getData(true)['message'];

        $this->assertStringContainsString('yazılamadı', $mesaj);
        // Mesaj hangi diski ve klasörün gerçek durumunu da söylemeli,
        // yoksa sunucuda sebebi aramak yine tahmine kalıyor.
        // (Testte Livewire diski 'tmp-for-tests'e zorlar.)
        $this->assertStringContainsString('Disk "tmp-for-tests"', $mesaj);
        $this->assertStringContainsString('klasör', $mesaj);
    }

    public function test_bos_yol_listesi_de_hata_sayilir(): void
    {
        $cevap = (new DosyaYuklemeTanisi)->handle(
            $this->dosyaliIstek(),
            fn () => new JsonResponse(['paths' => []]),
        );

        $this->assertSame(422, $cevap->getStatusCode());
    }

    public function test_cok_uzun_dosya_adi_bastan_reddedilir(): void
    {
        // Livewire geçici adı "30 rastgele + -meta + base64(ad) + - + uzanti"
        // diye kuruyor. base64 adı yaklaşık üçte bir büyüttüğü için ~158
        // karakterlik bir ad Linux'un 255 bayt sınırını aşıyor; yazma
        // "File name too long" ile düşüyor ve sessizce yutuluyor.
        $uzunAd = str_repeat('uzun-proje-gorseli-', 10).'.jpg';

        $this->assertGreaterThan(158, strlen($uzunAd), 'Test verisi sınırın altında kalmış.');

        $istek = Request::create(
            '/livewire/upload-file',
            'POST',
            files: ['files' => [UploadedFile::fake()->image($uzunAd)]],
        );

        $cagrildi = false;
        $cevap = (new DosyaYuklemeTanisi)->handle($istek, function () use (&$cagrildi) {
            $cagrildi = true;

            return new JsonResponse(['paths' => ['x']]);
        });

        $this->assertFalse($cagrildi, 'Yükleme diske kadar gitmemeliydi.');
        $this->assertSame(422, $cevap->getStatusCode());
        $this->assertStringContainsString('çok uzun', $cevap->getData(true)['message']);
        // Kullanıcıya ne kadar kısaltacağını da söylemeli.
        $this->assertMatchesRegularExpression('/en az \d+ karakter/u', $cevap->getData(true)['message']);
    }

    public function test_normal_uzunluktaki_ad_engellenmez(): void
    {
        $cevap = (new DosyaYuklemeTanisi)->handle(
            $this->dosyaliIstek(),
            fn () => new JsonResponse(['paths' => ['abc-meta-.jpg']]),
        );

        $this->assertSame(200, $cevap->getStatusCode());
    }

    public function test_basarili_yukleme_oldugu_gibi_gecer(): void
    {
        $cevap = (new DosyaYuklemeTanisi)->handle(
            $this->dosyaliIstek(),
            fn () => new JsonResponse(['paths' => ['abc-meta-.jpg']]),
        );

        $this->assertSame(200, $cevap->getStatusCode());
        $this->assertSame(['abc-meta-.jpg'], $cevap->getData(true)['paths']);
    }

    public function test_hata_cevabi_livewire_in_okuyabildigi_bicimde_doner(): void
    {
        // Livewire'ın _uploadErrored'ı gövdeyi birebir şöyle okuyor
        // (WithFileUploads.php:82):
        //     json_decode($errorsInJson, true)['errors']
        // Düz bir {"message": ...} dönersek orada "Undefined array key
        // errors" ile patlıyor; kullanıcı mesajı hiç görmüyor ve yükleme
        // kutusu "Yükleniyor"da asılı kalıyor. Canlıda bir kez yaşandı.
        $cevap = (new DosyaYuklemeTanisi)->handle(
            $this->dosyaliIstek(),
            fn () => new JsonResponse(['paths' => ['']]),
        );

        $govde = json_decode($cevap->getContent(), true);

        $this->assertArrayHasKey('errors', $govde);
        // Livewire tek dosyada `files.0`, çokluda `files` bölümünü alan
        // adıyla değiştiriyor; bu anahtar ikisinde de doğru yere bağlanır.
        $this->assertArrayHasKey('files.0', $govde['errors']);
        $this->assertIsArray($govde['errors']['files.0']);
        $this->assertNotEmpty($govde['errors']['files.0'][0]);
    }

    private function dosyaliIstek(): Request
    {
        return Request::create(
            '/livewire/upload-file',
            'POST',
            files: ['files' => [UploadedFile::fake()->image('deneme.jpg')]],
        );
    }
}
