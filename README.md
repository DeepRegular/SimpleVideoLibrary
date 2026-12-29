# SimpleVideoLibrary

フォルダに置いた動画を、ブラウザで一覧・検索・再生できるようにする PHP スクリプトです。家庭内や社内での動画配信を想定しています。データベースは使いません。

現在のバージョンは 2.0.0 です。1 系は公開していません。

![トップページ](docs/screenshot.png)

- フォルダ分けが、そのままカテゴリとシリーズになります。
- サムネイルと画質の表示は ffmpeg で自動的に作ります。
- タイトルとシリーズ名で検索できます。全角と半角、大文字と小文字は区別しません。
- 前回の続きから再生します。再生位置は、見ているブラウザに保存します。
- 前後の話へ移動でき、再生速度も変えられます。
- 外部の CDN は使わないので、インターネットにつながらない環境でも動きます。

## 必要なもの

- PHP 8.1 以上(mbstring 拡張が必要です)
- ffmpeg と ffprobe(libwebp に対応したもの)
- PHP が動く Web サーバー(Apache、nginx など)

Debian / Ubuntu では、次のコマンドで揃います。

```bash
sudo apt install php-cli php-mbstring ffmpeg
```

## 使い方

1. [Releases](https://github.com/DeepRegular/SimpleVideoLibrary/releases/latest) から Source code の zip をダウンロードし、中身を Web サーバーの公開フォルダに置きます。

2. その中に `Videos` フォルダを作り、動画を入れます。別の場所にある動画は、シンボリックリンクで `Videos` につなげます。

   ```
   Videos/
   ├── アニメ/              ← カテゴリ
   │   ├── 作品A/          ← シリーズ
   │   │   ├── 第1話.mp4
   │   │   └── 第2話.mp4
   │   └── 単発作品.mp4     ← シリーズなし
   └── 研修/
       └── 安全講習.mp4
   ```

3. 索引とサムネイルを作ります。

   ```bash
   php build_index.php
   ```

4. ブラウザで開きます。

動画を追加・移動・削除したら、もう一度 `php build_index.php` を実行します。処理するのは変更のあった動画だけです。cron で定期的に実行しても構いません。

```
*/30 * * * * php /var/www/html/videos/build_index.php
```

実行するユーザーには、設置したフォルダへの書き込み権限が必要です。

### フォルダとファイル名の決まり

- `Videos` の直下に置いた動画は載りません。必ずカテゴリのフォルダに入れてください。
- シリーズの下にさらにフォルダを作った場合も、同じシリーズとして扱います。
- ファイル名に `S01E01` のような話数があれば、その前の部分をシリーズ名にします。
- `1080p`、`BluRay`、`x264` などの語は、タイトルから取り除きます。
- 新着の順番は、動画に記録された作成日時で決めます。記録がなければファイルの更新日時を使います。

### 再生できる形式

動画は変換せずにそのまま配信します。再生できるかどうかは、見る側のブラウザによります。H.264 と AAC の mp4 なら、ほとんどのブラウザで再生できます。mkv と mov は中の形式次第です。avi は一覧には載りますが、ほとんどのブラウザで再生できません。

## 設定

`config.php` を作り、変えたい項目だけを書きます。

```php
<?php

return [
    'site_title' => '社内研修動画',
    'page_limit' => 24,
];
```

| 項目 | 既定値 | 意味 |
|---|---|---|
| `site_title` | `動画ライブラリ` | サイト名です。 |
| `page_limit` | `48` | 一覧の 1 ページあたりの件数です。 |
| `latest_limit` | `24` | トップページに出す新着の件数です。 |
| `extensions` | mp4、mkv、webm、mov、avi、m4v | 索引に載せる拡張子です。小文字で書きます。 |
| `ffmpeg` / `ffprobe` | `ffmpeg` / `ffprobe` | コマンドの場所です。PATH が通っていなければフルパスで書きます。 |
| `timezone` | `Asia/Tokyo` | 作成日時に時差の情報がない動画で使います。 |

見た目は `template/` の HTML と CSS で変えられます。

## 公開するときの注意

**ログイン機能はありません。** URL を知っている人は、誰でも動画を見られます。見る人を限りたい場合は、Web サーバー側で Basic 認証や IP アドレスの制限をかけてください。

**`index.json` には、サーバー内のファイルの場所が書かれています。** 外から見えないように、次の設定をしてください。

### Apache

同梱の `.htaccess` で遮断します。ただし `.htaccess` を無効にしている環境では効きません。Debian や Ubuntu の `/var/www` は、初期設定で無効になっています。その場合は、サイトの設定に次のように書きます。

```apache
<Directory /var/www/html/videos>
    AllowOverride AuthConfig FileInfo
</Directory>
```

### nginx

`/videos/` に置いた場合の例です。PHP の設定より前に書きます。

```nginx
location ~ ^/videos/(.*\.(json|tmp|lock|md)|LICENSE|(config|config\.default|build_index)\.php|\.git.*|\.htaccess)$ {
    deny all;
}
```

設定したら、`https://(サイトのアドレス)/index.json` を開き、403 になることを確かめてください。

### HTTPS をリバースプロキシで受ける場合

プロキシから `X-Forwarded-Proto: https` を渡してください。HTTPS 用のセキュリティヘッダーを付けるかどうかを、これで判断します。

## うまく動かないとき

- **シリーズ名やタイトルが古いまま**: 変更のない動画は前回の結果を使います。`index.json` を消してから `php build_index.php` を実行すると、すべて作り直します。サムネイルは残っていれば使い回します。
- **動画をすべて消したのに一覧に残る**: 動画が 1 本も見つからないときは、`index.json` を更新しません。動画を置いた場所に一時的につながらないだけで、一覧が空になるのを防ぐためです。空にしたい場合は、`index.json` の中身を `[]` にしてください。
- **サムネイルが出ない**: `php build_index.php` を手で実行し、表示されるエラーを確かめてください。

## ライセンス

[GPL-3.0](LICENSE) です。

動画プレーヤーに [Plyr](https://github.com/sampotts/plyr) 3.8.4(Copyright (c) 2017 Sam Potts、[MIT License](assets/plyr/LICENSE.md))を同梱しています。
