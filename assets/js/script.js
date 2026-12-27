jQuery(function ($) {
    // Google アナリティクスがページに入っているときだけ、クリックと表示を送る
    function track(event, label, extra) {
        if (typeof gtag !== 'undefined') {
            gtag('event', event, $.extend({
                'event_category': 'Kashiwazaki Related Posts',
                'event_label': label
            }, extra || {}));
        }
    }

    $(document).on('click', '.kashiwazaki-related-posts a', function () {
        var inSlider = $(this).closest('.kashiwazaki-related-posts-slider').length > 0;
        track('click', inSlider ? 'Slider Item Click' : 'Related Post Click', {
            'custom_parameters': { 'current_post': document.title, 'related_post': $.trim($(this).text()) }
        });
    });

    if (window.IntersectionObserver) {
        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    observer.unobserve(entry.target); // 1 回の閲覧で 1 回だけ数える
                    track('view_item_list', 'Related Posts Viewed');
                }
            });
        }, { threshold: 0.1 });

        $('.kashiwazaki-related-posts').each(function () {
            observer.observe(this);
        });
    }

    // スライダー
    var GAP = 10;
    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    $('.kashiwazaki-related-posts-slider').each(function () {
        var $slider = $(this);
        var $container = $slider.find('.kashiwazaki-slider-container');
        var $track = $slider.find('.kashiwazaki-slider-track');
        var $items = $track.find('.kashiwazaki-slider-item');
        var $prev = $slider.find('.kashiwazaki-slider-prev');
        var $next = $slider.find('.kashiwazaki-slider-next');
        var index = 0;
        var visible = 1;
        var timer = null;
        var stopped = reduceMotion; // 利用者が自分で送ったら、自動では動かさない

        function maxIndex() {
            return Math.max(0, $items.length - visible);
        }

        function update() {
            var width = $container.width();
            if (!width) {
                return;
            }
            var config = $.extend({ items_mobile: 1, items_tablet: 2, items_desktop: 3 }, window.kashiwazaki_slider_config);
            var wanted = window.innerWidth >= 1024 ? config.items_desktop : (window.innerWidth >= 768 ? config.items_tablet : config.items_mobile);
            visible = Math.max(1, parseInt(wanted, 10) || 1);
            index = Math.min(index, maxIndex());

            var itemWidth = (width - GAP * (visible - 1)) / visible;
            $items.css('width', itemWidth + 'px').each(function (i) {
                // 見えていない記事に、キーボードの移動が入らないようにする
                this.inert = i < index || i >= index + visible;
            });
            $track.css('transform', 'translateX(' + (-index * (itemWidth + GAP)) + 'px)');
            // ボタンは画像の高さの真ん中に置く（記事名に重ねない）
            var $image = $items.eq(index).find('.kashiwazaki-slider-image');
            $prev.add($next).css('top', $image.length ? ($image.outerHeight() / 2) + 'px' : '');
            $prev.prop('hidden', index <= 0);
            $next.prop('hidden', index >= maxIndex());
        }

        function move(step) {
            index = Math.max(0, Math.min(maxIndex(), index + step));
            update();
        }

        function pause() {
            clearInterval(timer);
            timer = null;
        }

        function play() {
            pause();
            if (stopped) {
                return;
            }
            timer = setInterval(function () {
                if (!document.hidden && maxIndex() > 0) {
                    index = index >= maxIndex() ? 0 : index + 1;
                    update();
                }
            }, 5000);
        }

        function userMove(step) {
            stopped = true;
            pause();
            move(step);
        }

        $prev.on('click', function () { userMove(-1); });
        $next.on('click', function () { userMove(1); });
        $(window).on('resize', update);

        // 指・マウスで横に送る（縦のスクロールは止めない）
        var startX = null;
        var swiped = false;
        $container.on('dragstart', function (event) { event.preventDefault(); });
        $container.on('pointerdown', function (event) {
            startX = event.clientX;
            swiped = false;
            pause();
        });
        $(document).on('pointerup pointercancel', function (event) {
            if (startX === null) {
                return;
            }
            var distance = startX - event.clientX;
            startX = null;
            if (event.type === 'pointerup' && Math.abs(distance) > 50) {
                swiped = true;
                userMove(distance > 0 ? 1 : -1);
            } else {
                play();
            }
        });
        $container.on('click', 'a', function (event) {
            if (swiped) { // 横に送ったあとの指離しで、記事へ移動しない
                event.preventDefault();
                event.stopPropagation();
                swiped = false;
            }
        });

        $slider.on('mouseenter focusin', pause);
        $slider.on('mouseleave focusout', play);

        update();
        play();
    });
});
