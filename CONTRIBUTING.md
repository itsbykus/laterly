# Katkı

Büyük bir değişiklikten önce issue açıp konuşalım. Güvenlik açıkları için [SECURITY.md](SECURITY.md) dosyasına bakın.

## Kurallar

- Framework, Composer paketi, npm, derleme adımı, CDN ve takip kodu eklenmez.
- Arayüz, e-postalar ve hata mesajları Türkçe, kod içi adlar İngilizcedir.
- Testlerde yalnızca `example.com` adresleri ve sahte anahtarlar kullanılır.
- Mektup metni hiçbir loga, hata mesajına veya API yanıtına yazılmaz.
- Toplanan veri veya saklama süresi değişirse `public/index.html` içindeki aydınlatma metni de değişir.

## Şema değişikliği

`src/db.php` içindeki `MIGRATIONS` listesine yeni bir numara ekleyin; yayımlanmış bir migration'ı değiştirmeyin. Deploy sırasında eski ve yeni sürüm kısa süre aynı veritabanını kullanır. Bu yüzden yeni migration bir önceki sürümle uyumlu olmalıdır: önce yeni alan eklenir, eski alan ancak sonraki sürümde kaldırılır.

## Pull request öncesinde

```sh
docker compose exec app php tests/run.php
bash tests/docker.sh
bash tests/secrets.sh
```

Katkılarınız AGPL-3.0 lisansıyla yayımlanır.
