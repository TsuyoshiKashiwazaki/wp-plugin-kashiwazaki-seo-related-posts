jQuery(function ($) {
    // 投稿タイプ・カテゴリの「すべて選ぶ・すべて外す・元に戻す」
    $('.ksrp-checks').on('click', '[data-ksrp-set]', function () {
        var mode = $(this).data('ksrp-set');
        $(this).closest('.ksrp-checks').find('input[type="checkbox"]').each(function () {
            this.checked = mode === 'reset' ? this.defaultChecked : mode === 'all';
        });
    });

    // 一度に見せる枚数は、スライダーを選んだときだけ出す
    $('.ksrp-shapes').on('change', 'input', function () {
        $('.ksrp-slider-row').prop('hidden', this.value !== 'slider');
    });

    // 投稿タイプ専用の設定を使うときだけ、欄を出す
    $('input[name="use_custom_settings"]').on('change', function () {
        $('#custom_settings_section').prop('hidden', this.value !== '1');
        $('#common_settings_info').prop('hidden', this.value === '1');
    });

    // 送信中の表示。投稿の編集画面では WordPress 本体のフォーム（公開・下書き保存）に干渉させない
    if (typeof kashiwazaki_related_posts_ajax === 'undefined' || !kashiwazaki_related_posts_ajax.is_settings_page) {
        return;
    }
    $('form').on('submit', function (event) {
        if (event.isDefaultPrevented()) {
            return;
        }
        var $buttons = $(this).find('input[type="submit"], button[type="submit"]').add(this.id ? $('[form="' + this.id + '"]') : null);
        // submit の最中に disabled にすると、押したボタンの値が送信されない
        setTimeout(function () {
            $buttons.prop('disabled', true);
        }, 0);
        setTimeout(function () {
            $buttons.prop('disabled', false);
        }, 5000);
    });
});
