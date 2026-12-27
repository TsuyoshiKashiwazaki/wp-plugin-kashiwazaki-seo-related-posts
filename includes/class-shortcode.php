<?php

if (!defined('ABSPATH')) exit;

class KashiwazakiSEORelatedPosts_Shortcode {

    private $related_posts;

    public function __construct($related_posts) {
        $this->related_posts = $related_posts;
        add_shortcode('kashiwazaki_related_posts', array($this, 'render_shortcode'));
        add_action('init', array($this, 'register_shortcode'));
    }

    public function register_shortcode() {
        static $filter_added = false;

        if (!$filter_added) {
            // 常にthe_contentフィルターを追加（カスタムフィールドで個別制御）
            add_filter('the_content', array($this, 'auto_insert_related_posts'));

            $filter_added = true;
        }
    }

    public function render_shortcode($atts) {

        $atts = shortcode_atts(array(
            'max_posts' => '',
            'use_ai' => 'auto',
            'post_id' => null,
            'post_types' => '',
            'template' => 'list',
            'show_excerpt' => 'true',
            'show_thumbnail' => 'true',
            'show_date' => 'false',
            'title' => '',
            'exclude' => '',
            'search_methods' => '',
            'filter_categories' => ''
        ), $atts, 'kashiwazaki_related_posts');

        $post_id = $atts['post_id'] ? absint($atts['post_id']) : get_the_ID();
        if (!$post_id || !get_post($post_id)) {
            return '';
        }

        // 大文字・前後の空白があっても通し、知らない形は初めの値（リスト）にする
        $atts['template'] = strtolower(trim($atts['template']));
        if (!in_array($atts['template'], array('default', 'list', 'grid', 'slider', 'card', 'minimal'), true)) {
            $atts['template'] = 'list';
        }

        // 省略した項目は、その記事に使う設定（記事ごと > 投稿タイプ別 > 共通）に合わせる
        $settings = kashiwazaki_seo_related_posts_get_post_settings($post_id);
        $max_posts = absint($atts['max_posts']);

        $filter_categories = $this->parse_list($atts['filter_categories'], array());
        if ($filter_categories) {
            $filter_categories = $this->resolve_categories($filter_categories);
            if (!$filter_categories) {
                // 書かれたカテゴリが 1 つも無いときは、絞り込みを外さずに何も出さない
                return '';
            }
        } else {
            $filter_categories = $settings['filter_categories'];
        }

        $search_methods = array_values(array_intersect(array('tags', 'categories', 'directory', 'title', 'excerpt'), array_map('strtolower', $this->parse_list($atts['search_methods'], array()))));

        $options = array(
            'max_posts' => $max_posts ? min(20, $max_posts) : $settings['max_posts'],
            'use_ai' => $this->parse_boolean_or_auto($atts['use_ai']),
            'method' => 'similarity',
            'exclude_current' => true,
            'post_types' => array_map('strtolower', $this->parse_list($atts['post_types'], $settings['target_post_types'])),
            'min_score' => 25,
            'exclude_ids' => array_filter(array_map('absint', $this->parse_list($atts['exclude'], array()))),
            'search_methods' => $search_methods ? $search_methods : $settings['search_methods'],
            'filter_categories' => $filter_categories
        );

        $related_posts = $this->related_posts->get_related_posts_cached($post_id, $options);

        // デバッグモード対応
        $debug_mode = get_option('kashiwazaki_seo_related_posts_debug_mode', false) && current_user_can('manage_options');
        $debug_output = '';
        $debug_info = '';

        if ($debug_mode) {
            $debug_info = get_post_meta($post_id, '_kashiwazaki_debug_info', true);
            if ($debug_info) {
                $debug_output = $this->render_debug_info($debug_info, $post_id);
            }
        }

        if (empty($related_posts)) {
            if ($debug_mode && $debug_info) {
                return $debug_output . '<div class="kashiwazaki-no-related-posts" style="padding: 20px; background: #fff3cd; border: 1px solid #ffc107; border-radius: 5px; margin: 20px 0;"><strong>⚠️ 関連記事が見つかりませんでした</strong><br>デバッグ情報を確認してください。</div>';
            }
            return '';
        }

        $html_output = $this->render_related_posts_html($related_posts, $atts);

        return $debug_output . $html_output;
    }

    public function auto_insert_related_posts($content) {
        // 表示中のページの本文だけに入れる。
        // 抜粋の自動作成（検索結果用の説明文など）や、ページの中で呼ばれるほかの記事の本文には入れない
        if (!is_singular() || !is_main_query() || doing_filter('get_the_excerpt') || doing_action('wp_head')) {
            return $content;
        }

        $current_post_id = get_the_ID();
        if (!$current_post_id || $current_post_id !== get_queried_object_id()) {
            return $content;
        }

        if (get_post_meta($current_post_id, '_kashiwazaki_seo_related_posts_enabled', true) !== '1') {
            return $content;
        }

        $settings = kashiwazaki_seo_related_posts_get_post_settings($current_post_id);
        $position = $settings['insert_position'];
        $related_html = $this->render_shortcode(array(
            'template' => in_array($settings['display_method'], array('list', 'grid', 'slider'), true) ? $settings['display_method'] : 'list',
            'title' => $settings['heading_text']
        ));
        // このあと本文のショートコードが処理されるため、記事名などの [ ] がショートコードとして動かないようにする
        $related_html = str_replace(array('[', ']'), array('&#91;', '&#93;'), $related_html);

        switch ($position) {
            case 'before_content':
                return $related_html . $content;
            case 'after_first_paragraph':
                $paragraphs = explode('</p>', $content);
                if (count($paragraphs) > 1) {
                    $paragraphs[0] .= '</p>' . $related_html;
                    return implode('</p>', $paragraphs);
                }
                return $content . $related_html;
            case 'after_content':
            default:
                return $content . $related_html;
        }
    }

    private function render_related_posts_html($related_posts, $atts) {
        $template = $atts['template'];
        $show_excerpt = $this->parse_boolean($atts['show_excerpt']);
        $show_thumbnail = $this->parse_boolean($atts['show_thumbnail']);
        $show_date = $this->parse_boolean($atts['show_date']);

        // 色・見出しタグは、記事ごと > 投稿タイプ別 > 共通の順に決める（ショートコードで post_id 指定時はその投稿を対象にする）
        $settings = kashiwazaki_seo_related_posts_get_post_settings(!empty($atts['post_id']) ? absint($atts['post_id']) : get_the_ID());

        $classes = array('kashiwazaki-related-posts');
        if ($template !== 'default') {
            $classes[] = 'template-' . $template;
        }
        $classes[] = 'theme-' . $settings['color_theme'];

        $output = '<div class="' . esc_attr(implode(' ', $classes)) . '">';

        if ($atts['title'] !== '') {
            $heading_tag = kashiwazaki_seo_related_posts_sanitize_heading_tag($settings['heading_tag']);
            $output .= '<' . $heading_tag . ' class="kashiwazaki-related-posts-title">' . esc_html($atts['title']) . '</' . $heading_tag . '>';
        }

        switch ($template) {
            case 'grid':
                $output .= $this->render_grid_template($related_posts, $show_excerpt, $show_thumbnail, $show_date);
                break;
            case 'list':
                $output .= $this->render_list_template($related_posts, $show_excerpt, $show_thumbnail, $show_date);
                break;
            case 'slider':
                $output .= $this->render_slider_template($related_posts, $show_excerpt, $show_thumbnail, $show_date);
                break;
            case 'minimal':
                $output .= $this->render_minimal_template($related_posts);
                break;
            case 'card':
                $output .= $this->render_card_template($related_posts, $show_excerpt, $show_thumbnail, $show_date);
                break;
            case 'default':
            default:
                $output .= $this->render_default_template($related_posts, $show_excerpt, $show_thumbnail, $show_date);
                break;
        }

        $output .= '</div>';

        return $output;
    }

    private function render_default_template($related_posts, $show_excerpt, $show_thumbnail, $show_date) {
        $output = '<div class="kashiwazaki-related-posts-list">';

        foreach ($related_posts as $related_post) {
            $post = $related_post['post'];
            $score = isset($related_post['score']) ? $related_post['score'] : 0;
            $method = isset($related_post['method']) ? $related_post['method'] : 'similarity';

            $output .= '<div class="kashiwazaki-related-post-item" data-score="' . esc_attr($score) . '" data-method="' . esc_attr($method) . '">';

            if ($show_thumbnail && has_post_thumbnail($post->ID)) {
                $output .= '<div class="kashiwazaki-related-post-thumbnail">';
                $output .= '<a href="' . esc_url(get_permalink($post->ID)) . '">';
                $output .= get_the_post_thumbnail($post->ID, 'thumbnail');
                $output .= '</a>';
                $output .= '</div>';
            }

            $output .= '<div class="kashiwazaki-related-post-content">';
            $title = mb_strlen($post->post_title) > 45 ? mb_substr($post->post_title, 0, 45) . '...' : $post->post_title;
            $output .= '<div class="kashiwazaki-related-post-title">';
            $output .= '<a href="' . esc_url(get_permalink($post->ID)) . '">' . esc_html($title) . '</a>';
            $output .= '</div>';

            if ($show_date) {
                $output .= '<div class="kashiwazaki-related-post-date">';
                $output .= esc_html(get_the_date('Y年m月d日', $post->ID));
                $output .= '</div>';
            }

            if ($show_excerpt) {
                $excerpt = kashiwazaki_seo_related_posts_excerpt($post);
                $output .= '<div class="kashiwazaki-related-post-excerpt">';
                $output .= esc_html($excerpt);
                $output .= '</div>';
            }

            $output .= '</div>';
            $output .= '</div>';
        }

        $output .= '</div>';
        return $output;
    }

    private function render_grid_template($related_posts, $show_excerpt, $show_thumbnail, $show_date) {
        $output = '<div class="kashiwazaki-related-posts-grid">';

        foreach ($related_posts as $related_post) {
            $post = $related_post['post'];

            $output .= '<div class="kashiwazaki-related-post-grid-item">';

            if ($show_thumbnail && has_post_thumbnail($post->ID)) {
                $output .= '<div class="kashiwazaki-related-post-thumbnail">';
                $output .= '<a href="' . esc_url(get_permalink($post->ID)) . '">';
                $output .= get_the_post_thumbnail($post->ID, 'medium', array('sizes' => '(max-width: 767px) 100vw, 480px'));
                $output .= '</a>';
                $output .= '</div>';
            }

            $output .= '<div class="kashiwazaki-related-post-content">';
            $title = mb_strlen($post->post_title) > 45 ? mb_substr($post->post_title, 0, 45) . '...' : $post->post_title;
            $output .= '<div class="kashiwazaki-related-post-title">';
            $output .= '<a href="' . esc_url(get_permalink($post->ID)) . '">' . esc_html($title) . '</a>';
            $output .= '</div>';

            if ($show_date) {
                $output .= '<div class="kashiwazaki-related-post-date">';
                $output .= esc_html(get_the_date('Y年m月d日', $post->ID));
                $output .= '</div>';
            }

            if ($show_excerpt) {
                $excerpt = kashiwazaki_seo_related_posts_excerpt($post);
                $output .= '<div class="kashiwazaki-related-post-excerpt">';
                $output .= esc_html($excerpt);
                $output .= '</div>';
            }

            $output .= '</div>';
            $output .= '</div>';
        }

        $output .= '</div>';
        return $output;
    }

    private function render_list_template($related_posts, $show_excerpt, $show_thumbnail, $show_date) {
        $output = '<ul class="kashiwazaki-related-posts-simple-list">';

        foreach ($related_posts as $related_post) {
            $post = $related_post['post'];

            $output .= '<li class="kashiwazaki-related-post-list-item">';
            $title = mb_strlen($post->post_title) > 40 ? mb_substr($post->post_title, 0, 40) . '...' : $post->post_title;
            $output .= '<a href="' . esc_url(get_permalink($post->ID)) . '">' . esc_html($title) . '</a>';

            if ($show_date) {
                $output .= ' <span class="kashiwazaki-related-post-date">(' . esc_html(get_the_date('Y年m月d日', $post->ID)) . ')</span>';
            }

            $output .= '</li>';
        }

        $output .= '</ul>';
        return $output;
    }

    private function render_minimal_template($related_posts) {
        $output = '<div class="kashiwazaki-related-posts-minimal">';

        foreach ($related_posts as $related_post) {
            $post = $related_post['post'];
            $output .= '<a href="' . esc_url(get_permalink($post->ID)) . '" class="kashiwazaki-related-post-minimal-link">';
            $output .= esc_html($post->post_title);
            $output .= '</a>';
        }

        $output .= '</div>';
        return $output;
    }

    private function render_card_template($related_posts, $show_excerpt, $show_thumbnail, $show_date) {
        $output = '<div class="kashiwazaki-related-posts-cards">';

        foreach ($related_posts as $related_post) {
            $post = $related_post['post'];

            $output .= '<div class="kashiwazaki-related-post-card">';
            $output .= '<a href="' . esc_url(get_permalink($post->ID)) . '" class="kashiwazaki-related-post-card-link">';

            if ($show_thumbnail && has_post_thumbnail($post->ID)) {
                $output .= '<div class="kashiwazaki-related-post-card-image">';
                $output .= get_the_post_thumbnail($post->ID, 'medium', array('sizes' => '(max-width: 767px) 100vw, 480px'));
                $output .= '</div>';
            }

            $output .= '<div class="kashiwazaki-related-post-card-content">';
            $title = mb_strlen($post->post_title) > 40 ? mb_substr($post->post_title, 0, 40) . '...' : $post->post_title;
            $output .= '<div class="kashiwazaki-related-post-card-title">' . esc_html($title) . '</div>';

            if ($show_date) {
                $output .= '<div class="kashiwazaki-related-post-card-date">';
                $output .= esc_html(get_the_date('Y年m月d日', $post->ID));
                $output .= '</div>';
            }

            if ($show_excerpt) {
                $excerpt = kashiwazaki_seo_related_posts_excerpt($post);
                $output .= '<div class="kashiwazaki-related-post-card-excerpt">';
                $output .= esc_html($excerpt);
                $output .= '</div>';
            }

            $output .= '</div>';
            $output .= '</a>';
            $output .= '</div>';
        }

        $output .= '</div>';
        return $output;
    }

    private function render_slider_template($related_posts, $show_excerpt, $show_thumbnail, $show_date) {
        static $slider_id = 0;
        $slider_id++;

        $output = '<div class="kashiwazaki-related-posts-slider" id="kashiwazaki-slider-' . $slider_id . '">';
        $output .= '<div class="kashiwazaki-slider-container">';
        $output .= '<div class="kashiwazaki-slider-track">';

        foreach ($related_posts as $related_post) {
            $post = $related_post['post'];

            $output .= '<div class="kashiwazaki-slider-item">';

            if ($show_thumbnail && has_post_thumbnail($post->ID)) {
                $output .= '<div class="kashiwazaki-slider-image">';
                $output .= '<a href="' . esc_url(get_permalink($post->ID)) . '">';
                $output .= get_the_post_thumbnail($post->ID, 'medium', array('sizes' => '(max-width: 767px) 100vw, 480px'));
                $output .= '</a>';
                $output .= '</div>';
            }

            $output .= '<div class="kashiwazaki-slider-content">';
            $title = mb_strlen($post->post_title) > 40 ? mb_substr($post->post_title, 0, 40) . '...' : $post->post_title;
            $output .= '<div class="kashiwazaki-slider-title">';
            $output .= '<a href="' . esc_url(get_permalink($post->ID)) . '">' . esc_html($title) . '</a>';
            $output .= '</div>';

            if ($show_date) {
                $output .= '<div class="kashiwazaki-slider-date">';
                $output .= esc_html(get_the_date('Y年m月d日', $post->ID));
                $output .= '</div>';
            }

            if ($show_excerpt) {
                $excerpt = kashiwazaki_seo_related_posts_excerpt($post);
                $output .= '<div class="kashiwazaki-slider-excerpt">';
                $output .= esc_html($excerpt);
                $output .= '</div>';
            }

            $output .= '</div>';
            $output .= '</div>';
        }

        $output .= '</div>';
        $output .= '<button type="button" class="kashiwazaki-slider-prev" aria-label="前の記事を見る">‹</button>';
        $output .= '<button type="button" class="kashiwazaki-slider-next" aria-label="次の記事を見る">›</button>';
        $output .= '</div>';
        $output .= '</div>';

        return $output;
    }

    /**
     * カンマ区切りの値を配列にする。空なら $default
     */
    private function parse_list($value, $default) {
        $items = array_values(array_filter(array_map('trim', preg_split('/[,，、]/u', (string) $value)), 'strlen'));
        return $items ? $items : $default;
    }

    /**
     * カテゴリの ID・スラッグ・名前を、ID にそろえる。見つからないものは除く
     */
    private function resolve_categories($values) {
        $ids = array();
        foreach ($values as $value) {
            $term = ctype_digit($value) ? get_term((int) $value, 'category') : false;
            if (!$term || is_wp_error($term)) {
                $term = get_term_by('slug', $value, 'category');
            }
            if (!$term) {
                $term = get_term_by('name', $value, 'category');
            }
            if ($term) {
                $ids[] = (int) $term->term_id;
            }
        }
        return array_values(array_unique($ids));
    }

    private function parse_boolean($value) {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function parse_boolean_or_auto($value) {
        if (strtolower(trim((string) $value)) === 'auto') {
            // 自動挿入と同じく、APIキーがあれば AI（関連記事の選び方の設定）を使う
            return kashiwazaki_seo_related_posts_get_api_key() !== '';
        }
        return $this->parse_boolean($value);
    }

    private function render_debug_info($debug_info, $post_id) {
        $output = '<div class="kashiwazaki-debug-panel" style="background: #f8f9fa; border: 2px solid #007bff; border-radius: 8px; padding: 20px; margin: 20px 0; font-family: monospace; font-size: 13px;">';
        $output .= '<h3 style="margin-top: 0; color: #007bff; font-size: 18px;">🔍 関連記事デバッグ情報（投稿ID: ' . esc_html($post_id) . '）</h3>';

        $output .= '<div style="background: white; padding: 15px; border-radius: 5px; margin-bottom: 15px;">';
        $output .= '<strong>📊 サマリー</strong><br>';
        $output .= '候補記事数: <span style="color: #28a745; font-weight: bold;">' . esc_html($debug_info['candidate_count']) . '件</span><br>';
        $output .= '最低スコア基準: <span style="color: #ffc107; font-weight: bold;">' . esc_html($debug_info['min_score']) . '点</span><br>';
        $output .= '基準を満たした記事: <span style="color: ' . ($debug_info['passed_count'] > 0 ? '#28a745' : '#dc3545') . '; font-weight: bold;">' . esc_html($debug_info['passed_count']) . '件</span><br>';
        $output .= '最終表示数: <span style="color: #17a2b8; font-weight: bold;">' . esc_html($debug_info['final_count']) . '件</span>';
        $output .= '</div>';

        if (!empty($debug_info['all_candidates'])) {
            $output .= '<div style="background: white; padding: 15px; border-radius: 5px;">';
            $output .= '<strong>📋 全候補記事の詳細（スコア順）</strong><br><br>';

            // スコア順にソート
            $candidates = $debug_info['all_candidates'];
            usort($candidates, function($a, $b) {
                return $b['total_score'] - $a['total_score'];
            });

            foreach ($candidates as $index => $candidate) {
                $bg_color = $candidate['passed'] ? '#d4edda' : '#f8d7da';
                $border_color = $candidate['passed'] ? '#28a745' : '#dc3545';
                $status_icon = $candidate['passed'] ? '✅' : '❌';

                $output .= '<div style="background: ' . $bg_color . '; border-left: 4px solid ' . $border_color . '; padding: 12px; margin-bottom: 10px; border-radius: 4px;">';
                $output .= '<strong>' . $status_icon . ' [' . ($index + 1) . '] ' . esc_html($candidate['title']) . '</strong><br>';
                $output .= '<small style="color: #666;">ID: ' . esc_html($candidate['post_id']) . '</small><br>';
                $output .= '<div style="margin-top: 8px;">';
                $output .= '<strong style="font-size: 16px; color: ' . $border_color . ';">合計スコア: ' . number_format($candidate['total_score'], 2) . '点</strong>';

                if (isset($candidate['details']['raw_scores'])) {
                    $output .= '<br><br><table style="width: 100%; border-collapse: collapse; margin-top: 5px;">';
                    $output .= '<tr style="background: rgba(0,0,0,0.05);"><th style="padding: 5px; text-align: left; border: 1px solid #ddd;">項目</th><th style="padding: 5px; text-align: right; border: 1px solid #ddd;">生スコア</th><th style="padding: 5px; text-align: right; border: 1px solid #ddd;">重み</th><th style="padding: 5px; text-align: right; border: 1px solid #ddd;">加重スコア</th></tr>';

                    foreach ($candidate['details']['raw_scores'] as $key => $raw_score) {
                        $weight = $candidate['details']['weights'][$key];
                        $weighted = $candidate['details']['weighted_scores'][$key];
                        $output .= '<tr>';
                        $output .= '<td style="padding: 5px; border: 1px solid #ddd;">' . esc_html($key) . '</td>';
                        $output .= '<td style="padding: 5px; text-align: right; border: 1px solid #ddd;">' . number_format($raw_score, 2) . '</td>';
                        $output .= '<td style="padding: 5px; text-align: right; border: 1px solid #ddd;">' . number_format($weight, 2) . '</td>';
                        $output .= '<td style="padding: 5px; text-align: right; border: 1px solid #ddd; font-weight: bold;">' . number_format($weighted, 2) . '</td>';
                        $output .= '</tr>';
                    }
                    $output .= '</table>';
                }

                $output .= '</div>';
                $output .= '</div>';
            }
            $output .= '</div>';
        }


        $output .= '</div>';

        return $output;
    }
}
