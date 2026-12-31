# Geleceğe Mektup

Bugün bir mektup yazın, seçtiğiniz tarihte e-postayla teslim edilsin. Üyelik ve şifre yoktur; mektup, e-postaya gelen 6 haneli kodla mühürlenir. Aynı yolla girilen “Mektuplarım” bölümünde teslim tarihi değiştirilebilir veya mektup iptal edilebilir.

PHP, SQLite ve sade HTML/CSS/JavaScript ile yazılmıştır. Framework, Composer paketi, npm, CDN ve takip kodu yoktur.

## Bilmeniz gereken sınırlar

- **Şifreleme anahtarı kaybolursa mektuplar kurtarılamaz.** Anahtarı veritabanı yedeklerinden ayrı bir yerde saklayın.
- Mektuplar sunucuda şifreli saklanır ve teslim edilmek üzere sistem tarafından açılır. Uçtan uca şifreleme yoktur: sunucuya ve anahtara erişen kişi mektupları okuyabilir.
- Mektup teslim edilirken tam metin e-posta servisinden geçer.
- “Gönderildi”, e-posta servisinin mesajı kabul ettiği anlamına gelir. Gelen kutusuna ulaştığını göstermez.
- Uygulama tek sunucuda çalışır. `/data` yerel diskte olmalıdır; NFS gibi ağ diskleri desteklenmez.
- Yazdığı adrese erişemeyen kişi o mektupları yönetemez. Bunun için alternatif bir yol yoktur.
- Mektubun gidebilmesi için alan adı, e-posta hesabı ve sunucu teslim gününde de çalışıyor olmalıdır.

## Yerel kurulum

Docker gerekir.

```sh
cp .env.example .env
openssl rand -base64 32   # ENCRYPTION_KEYS=k1:<çıktı>
openssl rand -base64 32   # HMAC_KEY=<çıktı>
docker compose up --build
```

İki anahtar farklı olmalıdır. `openssl` yoksa aynı işi `docker run --rm php:8.5-apache php -r 'echo base64_encode(random_bytes(32)), "\n";'` yapar.

Site http://localhost:8080 adresinde açılır. Yerelde e-posta gönderilmez; kodlar ve mektuplar dosyaya yazılır. En yenisini görmek için:

```sh
docker compose exec app sh -c 'cat "$(ls -t /data/dev-mail/*.txt | head -1)"'
```

### Testler

```sh
docker compose exec app php tests/run.php   # uygulama testleri
bash tests/docker.sh                        # imaj, kalıcılık ve eşzamanlılık denetimleri
bash tests/secrets.sh                       # her commit ve push öncesinde: gizli değer taraması
```

PHP 8.4 veya üstü kuruluysa uygulama testleri Docker olmadan da çalışır: `php tests/run.php`

## Ortam değişkenleri

| Değişken | Açıklama |
|---|---|
| `APP_ENV` | `production` veya `local` |
| `APP_NAME`, `APP_URL` | Site adı ve adresi. `APP_URL` tarayıcıdaki adresle birebir aynı olmalıdır, sonunda `/` olmaz |
| `SOURCE_URL` | Sayfa altındaki kaynak kod bağlantısı. AGPL gereği çalışan sürümün kaynağını göstermelidir |
| `CONTROLLER_NAME`, `CONTROLLER_EMAIL` | Aydınlatma metnindeki veri sorumlusu |
| `MAIL_DRIVER` | `log` (yalnızca yerel) veya `http` (Resend) |
| `MAIL_FROM`, `MAIL_API_KEY` | Gönderen adresi ve Resend API anahtarı |
| `ENCRYPTION_KEYS`, `ACTIVE_KEY_ID` | `kimlik:base64` listesi ve yeni mektuplarda kullanılacak kimlik |
| `HMAC_KEY` | Kod, oturum ve adres özetlerinin anahtarı |
| `TRUSTED_PROXIES` | Vekil sunucunun ağı, ör. `10.0.1.0/24`. Yanlışsa IP sınırı bütün ziyaretçileri tek kişi sayar |
| `HEARTBEAT_URL` | İsteğe bağlı. Hatasız her `send.php` çalışmasından sonra çağrılır |
| `BACKUP_KEEP` | İsteğe bağlı. Tutulacak yedek sayısı, varsayılan 14 |
| `RATE_CODE_COOLDOWN_SECONDS` | İsteğe bağlı. Aynı adrese iki kod arasındaki süre, varsayılan 60 |
| `RATE_CODES_PER_EMAIL_HOUR`, `RATE_CODES_PER_IP_HOUR` | İsteğe bağlı. Saatlik kod sınırı, varsayılan 5 ve 20 |
| `RATE_SEALS_PER_SENDER_DAY`, `RATE_SEALS_PER_RECIPIENT_DAY` | İsteğe bağlı. Günlük mühür sınırı, varsayılan 5 ve 3. Kişinin kendine yazdıkları da alıcı sınırına girer |

Üretimde isteğe bağlı olanlar dışındaki bütün değişkenler zorunludur. Biri eksikse, `/data` bağlı değilse veya anahtarlar veritabanıyla uyuşmuyorsa konteyner nedenini yazıp durur.

### Şifreleme anahtarını yenileme

Eski anahtarı silmeden yenisini ekleyin ve etkin kimliği değiştirin: `ENCRYPTION_KEYS=k1:...,k2:...` ve `ACTIVE_KEY_ID=k2`. Eski anahtarla yazılmış son mektup silinene kadar `k1` listede kalmalıdır; bu 10 yıldan uzun sürebilir. `HMAC_KEY` değiştirilemez.

## E-posta servisi

`http` sürücüsü [Resend](https://resend.com/docs/api-reference/emails/send-email) için yazılmıştır. Başka bir servis için `src/mail.php` içindeki `HttpMailer` sınıfını ve `public/index.html` içindeki aydınlatma metnini değiştirin.

1. Resend'de gönderen alan adını ekleyin ve verdiği **SPF** ve **DKIM** kayıtlarını DNS'e girin.
2. Alan adı için bir **DMARC** kaydı ekleyin (`_dmarc` adında TXT). İzlemek için `v=DMARC1; p=none; rua=mailto:<adresiniz>` ile başlayın, raporlar temizse `quarantine` değerine geçin.
3. Yalnızca gönderim izni olan bir API anahtarı oluşturun.
4. Planın günlük ve aylık gönderim kotasını kontrol edin. Yılbaşı gibi günlerde çok sayıda mektup aynı gün gidebilir. Kota hatası da başarısız deneme sayılır; beşinci denemeden sonra mektup `failed` olur.
5. Yayına almadan önce kendi adresinize kod göndererek deneyin.

## Coolify kurulumu

1. **Kaynak:** GitHub App ile depoyu bağlayın. `main` dalını ve **Dockerfile** build pack'ini seçin. `compose.yaml` yalnızca yerel geliştirme içindir.
2. **Ağ:** **Ports Exposes** alanına `8080` yazın. Alan adını `https://` ile girin. Sunucuda port yayımlamayın; bu, kesintisiz güncellemeyi kapatır.
3. **Kalıcı alan, ilk deploy'dan önce:** **Persistent Storage > Add > Volume Mount** ile adlandırılmış bir volume ekleyin, **Destination Path** `/data` olsun. Volume yoksa konteyner başlamaz.
4. **Ortam değişkenleri:** Yukarıdaki tabloyu girin. Hepsinde **Build time** ayarını **Not available during build** yapın. `TRUSTED_PROXIES` için sunucuda `docker network inspect coolify` komutunun gösterdiği `Subnet` değerini kullanın. Alan adı Cloudflare gibi ikinci bir vekilin arkasındaysa IP sınırı ziyaretçi yerine o vekilin adresini sayar; “DNS only” kullanın.
5. **Sağlık denetimi:** Coolify'daki **Healthcheck** sayfasını kapalı tutun. Açık olursa imajdaki `HEALTHCHECK` devre dışı kalır.
6. **Zamanlanmış görevler:** **Scheduled Tasks** bölümünde ekleyin. Saatler sunucunun saat dilimine göredir. İstanbul saatiyle 09:00 denetimi `send.php` içindedir.

   | Görev | Komut | Sıklık | Timeout |
   |---|---|---|---|
   | Teslimat | `php /app/bin/send.php` | `7 * * * *` | 300 |
   | Bakım | `php /app/bin/maintain.php` | `23 3 * * *` | 300 |
   | Yedek | `php /app/bin/backup.php` | `41 2 * * *` | 300 |

7. **Bildirimler:** Görev hatası bildirimlerini açın. **Coolify, 10 kez üst üste ve 24 saatten uzun süre başarısız olan görevi kendiliğinden kapatır.** Kapanan teslimat görevi mektup göndermez. Hatayı giderdikten sonra görevin açık olduğunu kontrol edin ve gerekiyorsa **Enable** deyin. `HEARTBEAT_URL` ile dışarıdan izlemek bu durumu da yakalar.
8. **Otomatik deploy:** **Advanced > Deployment > Auto deploy** ayarını **Deploy on push (webhooks)** yapın. Coolify CI sonucunu beklemez, bu yüzden önce aşağıdaki dal korumasını kurun.
9. **Preview deployment'ları kapalı tutun.** Depo herkese açıktır; yabancı bir pull request sunucunuzda kod çalıştırabilir.
10. **Sunucu dışı yedek:** Aşağıdaki bölümü uygulayın ve geri yüklemeyi bir kez deneyin.
11. **Geri dönme:** Kötü bir sürümde **Rollback** ile önceki imaja dönün. Bu işlem veritabanını geri almaz. Migration'lar bir önceki sürümle uyumlu yazıldığı için buna gerek yoktur.

## Yedekler

`backup.php`, çalışan veritabanının tutarlı bir kopyasını `/data/backups/app-TARİH.sqlite` olarak yazar ve son 14 yedeği tutar. Migration'dan önce de otomatik yedek alınır.

- **Yedekleri sunucu dışındaki özel bir alana da kopyalayın.** Volume ile aynı diskteki yedek, disk bozulunca kaybolur.
- Canlı `app.sqlite` dosyasını kopyalamak yedek değildir; son işlemler eksik veya dosya bozuk olabilir. Yalnızca `backups/` klasörünü kopyalayın.
- **Şifreleme anahtarını yedeklerden ayrı saklayın.** İkisi birlikte sızarsa mektuplar okunur. Anahtar kaybolursa hiçbir yedek açılamaz.
- Silinen mektuplar, yedeklerin süresi dolana kadar yedeklerde kalır. Sunucu dışındaki kopyalar için de bir süre belirleyin.

En yeni yedeğin açılıp okunabildiğini doğrulamak için:

```sh
php /app/bin/restore-check.php
php /app/bin/restore-check.php /data/backups/app-20300101-024100.sqlite
```

### Yedekten dönme

Yedekten sonraki değişiklikler kaybolur: yeni mektuplar silinir, iptal edilenler geri gelir ve o arada teslim edilenler yeniden gönderilir.

1. Coolify'da uygulamayı durdurun.
2. Sunucuda dosyaları değiştirin. Eski `-wal` ve `-shm` dosyaları kalırsa geri yüklenen veritabanı bozulur.

   ```sh
   docker run --rm --user www-data -v VOLUME_ADI:/data php:8.5-apache sh -c '
     cd /data &&
     mkdir -p eski && mv app.sqlite* eski/ &&
     cp backups/app-TARİH.sqlite app.sqlite'
   ```

3. Uygulamayı aynı anahtarlarla başlatın ve bir mektubun listede göründüğünü kontrol edin.
4. Her şey yolundaysa `/data/eski` klasörünü silin.

## GitHub ayarları

Coolify, `main` dalına gelen her şeyi yayına alır. **Settings > Rules > Rulesets** bölümünde `main` için şunları açın:

- Doğrudan push yerine pull request zorunluluğu
- `test` denetiminin geçme zorunluluğu
- Zorla push ve dal silme engeli

**Settings > Advanced Security** bölümünde özel güvenlik bildirimini (private vulnerability reporting) ve gizli değer taramasını açın.

Gizli bir değer push edildiyse silmek yetmez, anahtarı yenileyin.

## Yayından önce

Sitedeki aydınlatma metni bir **taslaktır** ve `[DOLDUR]` alanları içerir. Yayından önce alanları doldurun ve metni bir hukukçuya inceletin. Saklama süreleri veya e-posta servisi değişirse metni de güncelleyin.

## Lisans

[AGPL-3.0](LICENSE). Değiştirilmiş bir sürümü başkalarına hizmet olarak sunarsanız kaynak kodunu da sunmanız gerekir.
