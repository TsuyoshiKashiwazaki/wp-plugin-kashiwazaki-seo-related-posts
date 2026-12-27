<?php

if (!defined('ABSPATH')) exit;

class KashiwazakiSEORelatedPosts_Widget extends WP_Widget {

    private $related_posts;

    public function __construct($related_posts) {
        $this->related_posts = $related_posts;

        parent::__construct(
            'kashiwazaki_seo_related_posts_widget',
            'Kashiwazaki SEO Related Posts',
            array(
                'description' => 'AI・タグ・カテゴリから関連記事を表示'
            )
        );

        add_action('widgets_init', array($this, 'register_widget'));
    }

    public function register_widget() {
        register_widget($this);
    }

    public function widget($args, $instance) {
        if (!is_single() && !is_page()) {
            return;
        }

        // サイドバーでは、直前のほかの一覧で表示中の記事が入れ替わっていることがあるため、ページの記事を直接見る
        $current_post_id = get_queried_object_id();
        if (!$current_post_id) {
            return;
        }

        $settings = kashiwazaki_seo_related_posts_get_post_settings($current_post_id);

        $title = !empty($instance['title']) ? $instance['title'] : $settings['heading_text'];
        $max_posts = !empty($instance['max_posts']) ? max(1, min(20, absint($instance['max_posts']))) : 5;
        $show_thumbnail = !empty($instance['show_thumbnail']);
        $show_excerpt = !empty($instance['show_excerpt']);
        $show_date = !empty($instance['show_date']);

        $post_types = !empty($instance['post_types']) ? array_filter(array_map('trim', explode(',', $instance['post_types'])), 'strlen') : array();

        $related_posts = $this->related_posts->get_related_posts_cached($current_post_id, array(
            'max_posts' => $max_posts,
            'use_ai' => !empty($instance['use_ai']),
            'method' => 'similarity',
            'exclude_current' => true,
            'post_types' => $post_types ? array_values($post_types) : $settings['target_post_types'],
            'min_score' => 25,
            'search_methods' => $settings['search_methods'],
            'filter_categories' => $settings['filter_categories']
        ));

        if (empty($related_posts)) {
            return;
        }

        echo $args['before_widget'];

        if ($title) {
            echo $args['before_title'] . apply_filters('widget_title', $title) . $args['after_title'];
        }

        echo '<div class="kashiwazaki-related-posts-widget">';

        foreach ($related_posts as $related_post) {
            $post = $related_post['post'];
            $score = isset($related_post['score']) ? $related_post['score'] : 0;
            $method = isset($related_post['method']) ? $related_post['method'] : 'similarity';

            echo '<div class="kashiwazaki-related-post-widget-item" data-score="' . esc_attr($score) . '" data-method="' . esc_attr($method) . '">';

            if ($show_thumbnail && has_post_thumbnail($post->ID)) {
                echo '<div class="kashiwazaki-related-post-widget-thumbnail">';
                echo '<a href="' . esc_url(get_permalink($post->ID)) . '">';
                echo get_the_post_thumbnail($post->ID, 'thumbnail');
                echo '</a>';
                echo '</div>';
            }

            echo '<div class="kashiwazaki-related-post-widget-content">';
            echo '<h4 class="kashiwazaki-related-post-widget-title">';
            echo '<a href="' . esc_url(get_permalink($post->ID)) . '">' . esc_html($post->post_title) . '</a>';
            echo '</h4>';

            if ($show_date) {
                echo '<div class="kashiwazaki-related-post-widget-date">';
                echo esc_html(get_the_date('Y年m月d日', $post->ID));
                echo '</div>';
            }

            if ($show_excerpt) {
                $excerpt = kashiwazaki_seo_related_posts_excerpt($post);
                echo '<div class="kashiwazaki-related-post-widget-excerpt">';
                echo esc_html($excerpt);
                echo '</div>';
            }

            echo '</div>';
            echo '</div>';
        }

        echo '</div>';

        echo $args['after_widget'];
    }

    public function form($instance) {
        // 追加したばかりのウィジェットは、AI とサムネイルを使う状態から始める
        if (empty($instance)) {
            $instance = array('use_ai' => 1, 'show_thumbnail' => 1);
        }
        $title = !empty($instance['title']) ? $instance['title'] : '';
        $max_posts = !empty($instance['max_posts']) ? $instance['max_posts'] : 5;
        $use_ai = !empty($instance['use_ai']) ? true : false;
        $show_thumbnail = !empty($instance['show_thumbnail']) ? true : false;
        $show_excerpt = !empty($instance['show_excerpt']) ? true : false;
        $show_date = !empty($instance['show_date']) ? true : false;
        $post_types = !empty($instance['post_types']) ? $instance['post_types'] : '';
        ?>
        <p>
            <label for="<?php echo esc_attr($this->get_field_id('title')); ?>">タイトル:</label>
            <input class="widefat" id="<?php echo esc_attr($this->get_field_id('title')); ?>" name="<?php echo esc_attr($this->get_field_name('title')); ?>" type="text" value="<?php echo esc_attr($title); ?>" placeholder="関連記事">
            <small>空欄なら、設定画面の「関連記事見出し」を使います。</small>
        </p>

        <p>
            <label for="<?php echo esc_attr($this->get_field_id('max_posts')); ?>">表示する記事の数（1〜20）:</label>
            <input class="tiny-text" id="<?php echo esc_attr($this->get_field_id('max_posts')); ?>" name="<?php echo esc_attr($this->get_field_name('max_posts')); ?>" type="number" step="1" min="1" max="20" value="<?php echo esc_attr($max_posts); ?>" size="3">
        </p>

        <p>
            <label for="<?php echo esc_attr($this->get_field_id('post_types')); ?>">関連記事に選ぶ投稿タイプ:</label>
            <input class="widefat" id="<?php echo esc_attr($this->get_field_id('post_types')); ?>" name="<?php echo esc_attr($this->get_field_name('post_types')); ?>" type="text" value="<?php echo esc_attr($post_types); ?>" placeholder="post,page">
            <small>英数字の名前（post など）を、カンマで区切って書きます。空欄なら、設定画面の「投稿タイプ」を使います。</small>
        </p>

        <p>
            <input class="checkbox" type="checkbox" <?php checked($use_ai); ?> id="<?php echo esc_attr($this->get_field_id('use_ai')); ?>" name="<?php echo esc_attr($this->get_field_name('use_ai')); ?>">
            <label for="<?php echo esc_attr($this->get_field_id('use_ai')); ?>">AI で選ぶ（APIキーの設定が必要）</label>
        </p>

        <p>
            <input class="checkbox" type="checkbox" <?php checked($show_thumbnail); ?> id="<?php echo esc_attr($this->get_field_id('show_thumbnail')); ?>" name="<?php echo esc_attr($this->get_field_name('show_thumbnail')); ?>">
            <label for="<?php echo esc_attr($this->get_field_id('show_thumbnail')); ?>">サムネイル画像を表示</label>
        </p>

        <p>
            <input class="checkbox" type="checkbox" <?php checked($show_excerpt); ?> id="<?php echo esc_attr($this->get_field_id('show_excerpt')); ?>" name="<?php echo esc_attr($this->get_field_name('show_excerpt')); ?>">
            <label for="<?php echo esc_attr($this->get_field_id('show_excerpt')); ?>">抜粋を表示</label>
        </p>

        <p>
            <input class="checkbox" type="checkbox" <?php checked($show_date); ?> id="<?php echo esc_attr($this->get_field_id('show_date')); ?>" name="<?php echo esc_attr($this->get_field_name('show_date')); ?>">
            <label for="<?php echo esc_attr($this->get_field_id('show_date')); ?>">投稿日を表示</label>
        </p>
        <?php
    }

    public function update($new_instance, $old_instance) {
        $instance = array();
        $instance['title'] = (!empty($new_instance['title'])) ? sanitize_text_field($new_instance['title']) : '';
        $instance['max_posts'] = (!empty($new_instance['max_posts'])) ? max(1, min(20, absint($new_instance['max_posts']))) : 5;
        $instance['use_ai'] = (!empty($new_instance['use_ai'])) ? 1 : 0;
        $instance['show_thumbnail'] = (!empty($new_instance['show_thumbnail'])) ? 1 : 0;
        $instance['show_excerpt'] = (!empty($new_instance['show_excerpt'])) ? 1 : 0;
        $instance['show_date'] = (!empty($new_instance['show_date'])) ? 1 : 0;
        $instance['post_types'] = (!empty($new_instance['post_types'])) ? sanitize_text_field($new_instance['post_types']) : '';

        return $instance;
    }
}
