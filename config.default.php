<?php

/*
 * 設定の既定値
 *
 * このファイルは編集せず、変えたい項目だけを config.php に書いてください。
 * 書き方は README を参照。
 */

return [
    // サイト名
    'site_title' => '動画ライブラリ',

    // 一覧の1ページあたりの件数
    'page_limit' => 48,

    // トップページに出す新着の件数
    'latest_limit' => 24,

    // 索引に載せる拡張子（小文字）
    'extensions' => ['mp4', 'mkv', 'webm', 'mov', 'avi', 'm4v'],

    // コマンドの場所。PATH が通っていなければフルパスで書く
    'ffmpeg'  => 'ffmpeg',
    'ffprobe' => 'ffprobe',

    // 動画に撮影日時の時差が入っていないときに使うタイムゾーン
    'timezone' => 'Asia/Tokyo',
];
