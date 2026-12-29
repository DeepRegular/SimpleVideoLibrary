document.addEventListener('DOMContentLoaded', () => {

    const video = document.getElementById('player');

    if (!video) {
        return;
    }

    // Plyr初期化
    const player = new Plyr(video, {

        iconUrl: 'assets/plyr/plyr.svg',

        ratio: '16:9',

        controls: [
            'play-large',
            'play',
            'progress',
            'current-time',
            'mute',
            'volume',
            'settings',
            'fullscreen'
        ],

        clickToPlay: true,

        settings: ['speed'],

        speed: {
            selected: 1,
            options: [0.5, 1, 1.25, 1.5, 2]
        },

        // 経過時間表示（カウントアップ）
        invertTime: false
    });

    /**
     * episode単位のユニークキー生成
     * - data-episode必須
     * - フォールバックでURL使用
     */
    const episodeId =
    video.dataset.episode ||
    location.pathname + location.search;

    const STORAGE_KEY = 'vlb_pos_' + episodeId;

    const THRESHOLD_SECONDS = 10;

    /**
     * localStorageはブラウザ設定で例外になることがある
     */
    const storage = (method, ...args) => {
        try {
            return localStorage[method](...args);
        } catch {
            return null;
        }
    };

    /**
     * 再生位置復元
     */
    const restorePosition = () => {

        const saved = Number(storage('getItem', STORAGE_KEY) || 0);

        if (!saved) {
            return;
        }

        const duration = player.duration;

        if (duration && saved < duration - THRESHOLD_SECONDS) {
            player.currentTime = saved;
        }
    };

    // キャッシュ済みだと、ここに来る前にloadedmetadataが済んでいる
    if (video.readyState >= HTMLMediaElement.HAVE_METADATA) {
        restorePosition();
    } else {
        video.addEventListener('loadedmetadata', restorePosition, { once: true });
    }

    /**
     * 再生中の位置保存
     */
    player.on('timeupdate', () => {

        if (!player.paused && !player.ended) {

            storage(
                'setItem',
                STORAGE_KEY,
                String(Math.floor(player.currentTime))
            );
        }
    });

    /**
     * 再生終了時クリア
     */
    player.on('ended', () => {
        storage('removeItem', STORAGE_KEY);
    });

});
