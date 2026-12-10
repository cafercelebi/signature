# Signature CRM – cPanel Kurulum Rehberi

Signature CRM; web sitelerinizde her gün yapılan değişiklikleri raporlayan, Google Search Console ve
Google Analytics 4 verilerini (SEO, organik trafik) gösteren, login ekranlı ve admin/kullanıcı rollü bir
PHP + MySQL uygulamasıdır. Arayüz tamamen İngilizcedir.

**Gereksinimler:** PHP 7.4 veya üstü (8.1+ önerilir), MySQL 5.7+ / MariaDB 10.3+, PHP eklentileri:
`pdo_mysql`, `curl`, `openssl`, `dom`, `simplexml`, `mbstring` (cPanel'de çoğunlukla açık gelir).

---

## 1. Veritabanı oluşturun
1. cPanel → **MySQL® Databases** (MySQL Veritabanları).
2. **Create New Database:** örn. `crm` → cPanel bunu `kullaniciadi_crm` yapar.
3. **Add New User:** örn. `crmuser`, güçlü bir şifre verin → `kullaniciadi_crmuser`.
4. **Add User To Database:** kullanıcıyı veritabanına ekleyin ve **ALL PRIVILEGES** seçin.
5. Veritabanı adını, kullanıcı adını ve şifreyi bir kenara not edin.

## 2. Dosyaları yükleyin
Önerilen: ayrı bir alt alan adı, örn. `crm.signaturechauffeurs.com.au`
(cPanel → **Domains / Subdomains** → yeni subdomain; kök klasörü örn. `public_html/crm`).

1. cPanel → **File Manager** → subdomain klasörüne girin (örn. `public_html/crm`).
2. **Upload** ile `signature-crm.zip` dosyasını yükleyin.
3. Zip'e sağ tıklayın → **Extract**. İçinden çıkan `signature-crm` klasörünün **içindekileri**
   doğrudan `public_html/crm` içine taşıyın (index.php, login.php, install.php … aynı klasörde olmalı).
4. Zip dosyasını silebilirsiniz.

## 3. PHP sürümünü kontrol edin
cPanel → **Select PHP Version** (veya **MultiPHP Manager**) → bu alan adı için **PHP 8.1 veya üstü**
seçin. Extensions sekmesinde `pdo_mysql`, `curl`, `mbstring`, `dom` işaretli olsun.

## 4. Kurulum sihirbazını çalıştırın
1. Tarayıcıda açın: `https://crm.signaturechauffeurs.com.au/install.php`
2. Gereksinim listesinin hepsi **OK** olmalı.
3. 1. adımdaki veritabanı bilgilerini girin (host genelde `localhost`).
4. Admin hesabınızı oluşturun (en az 10 karakter, harf + rakam).
5. "Add the Signature websites" kutusu işaretliyse Chauffeurs, Limousines ve Garage siteleri
   Search Console / GA4 ayarlarıyla hazır eklenir.
6. **Install** → kurulum bitince **install.php dosyasını File Manager'dan SİLİN** (güvenlik için önemli).

## 5. SSL (HTTPS)
cPanel → **SSL/TLS Status** → subdomain için **Run AutoSSL**. Sonra isterseniz `.htaccess`
içindeki "Force HTTPS" satırlarının başındaki `#` işaretlerini kaldırın.

## 6. Veri kaynağını bağlayın (Settings & APIs)
Admin olarak giriş yapın → sol menü **Settings & APIs**. İki seçenek var:

### Seçenek A – Google API (ücretsiz, önerilen)
1. https://console.cloud.google.com → yeni proje oluşturun (örn. "Signature CRM").
2. **APIs & Services → Library**: **Google Search Console API** ve **Google Analytics Data API**'yi **Enable** edin.
3. **IAM & Admin → Service Accounts → Create service account** (rol vermeniz gerekmez).
4. Oluşan hesaba girin → **Keys → Add key → Create new key → JSON** → dosya iner.
5. JSON dosyasını Not Defteri ile açın, **tüm içeriği** CRM'deki "Service account JSON key" kutusuna yapıştırın,
   "Google APIs directly" seçeneğini işaretleyin → **Save settings**.
6. Kaydettikten sonra sayfada service account e-postası görünür (…@….iam.gserviceaccount.com). Bu e-postayı:
   - **Search Console** → her site → Settings → **Users and permissions → Add user** → izin: *Restricted*
   - **GA4** → Admin → **Property access management → +** → rol: *Viewer*
   olarak ekleyin.
7. **Run connection test** butonuyla bağlantıyı test edin.

### Seçenek B – Windsor.ai
Windsor.ai hesabınızda Search Console ve GA4 zaten bağlıysa: Windsor.ai → Settings → **API key**'i kopyalayın,
CRM'de "Windsor.ai" seçip anahtarı yapıştırın → Save → Run connection test.

### İsteğe bağlı – DataForSEO
Sıralanan anahtar kelime sayısı, domain rank, backlink sayısı için DataForSEO API login/şifresini girin
(dataforseo.com, kullandıkça öde). Konum kodu 2036 = Avustralya.

Tüm API anahtarları veritabanında **şifrelenmiş** olarak saklanır; kod içinde hiçbir şifre yoktur.

## 7. Web sitelerini ayarlayın (Websites)
Her site için:
- **Search Console property:** domain mülkü `sc-domain:signaturechauffeurs.com.au`, URL mülkü `https://signaturelimousines.com.au/`
- **GA4 property ID:** sadece rakam (GA4 → Admin → Property details). Chauffeurs: `371277676`, Limos: `540588643`
- **Key pages:** her gün kontrol edilecek önemli sayfalar, her satıra bir tane (örn. `/wedding-cars/`). Ana sayfa her zaman dahildir.
- Sitemap boş bırakılırsa robots.txt veya `/sitemap.xml` otomatik bulunur.

Dashboard'da **Sync data** ile verileri hemen çekebilir, **Run crawl now** ile ilk taramayı başlatabilirsiniz.
İlk tarama "baseline" (başlangıç kaydı) olur; değişiklikler ikinci taramadan itibaren raporlanır.

## 8. Günlük otomatik çalışma (Cron Job)
cPanel → **Cron Jobs** → **Add New Cron Job**:
- Common Settings: **Once Per Day** (veya Minute `0`, Hour `6` → her sabah 06:00)
- Command: Settings sayfasındaki "Cron jobs" kutusunda hazır komut yazar, onu kopyalayın. Örnek:

```
/usr/local/bin/php /home/KULLANICIADI/public_html/crm/cron/run.php all >/dev/null 2>&1
```

Bu komut her gün: Search Console + GA4 (+ DataForSEO) verilerini günceller, sitemap ve önemli sayfaları tarar,
değişiklikleri kaydeder ve (açıksa) e-posta raporu gönderir.
CLI PHP çalışmazsa Settings sayfasındaki **URL (wget)** komutunu kullanın.

## 9. Kullanıcılar
**Users → Add user**:
- **Admin:** her şeye erişir (siteler, kullanıcılar, API ayarları, log).
- **User:** sadece dashboard ve raporları görür; isterseniz sadece belirli sitelere yetki verebilirsiniz.

Şifresini unutan kullanıcının şifresini admin, Users → Edit ekranından yeniler.

## 10. Günlük e-posta raporu
Settings → **Daily email report** → kutuyu işaretleyin, alıcı e-postaları ve kendi alan adınızdan bir
gönderen adresi (örn. `crm@signaturechauffeurs.com.au`) girin. Değişiklik bulunan günlerde rapor gelir.

---

## Sorun giderme
| Sorun | Çözüm |
|---|---|
| install.php "Folder is writable" Missing | File Manager → klasör izinleri 755, `storage` klasörü 755 |
| 500 Internal Server Error | PHP sürümünü 8.1+ yapın; `.htaccess` içinde hata varsa `Options -Indexes` satırını silin |
| "Google API error (403)" | Service account e-postası Search Console / GA4'e eklenmemiş veya API'ler enable edilmemiş |
| Search Console verisi boş | Property yazımı birebir olmalı (`sc-domain:` ön eki veya sondaki `/`) |
| Sitemap hata veriyor | Websites → Sitemap URL alanına tam sitemap adresini yazın |
| Cron çalışmıyor | Settings sayfasındaki "Last cron run" değerine bakın; komuttaki PHP yolunu hostinginize göre düzeltin (`/usr/local/bin/php` veya `/opt/cpanel/ea-php81/root/usr/bin/php`) |

Güncelleme yaparken `config.php` dosyasını **silmeyin ve değiştirmeyin** (API şifrelerini çözen anahtar oradadır).
