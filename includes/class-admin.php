<?php

if (!defined('ABSPATH')) exit;

class KashiwazakiSEORelatedPosts_Admin {

    private $api;
    private $related_posts;
    private $embeddings;

    public function __construct($api, $related_posts, $embeddings) {
        $this->api = $api;
        $this->related_posts = $related_posts;
        $this->embeddings = $embeddings;
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('add_meta_boxes', array($this, 'add_metabox'));
        add_action('save_post', array($this, 'save_metabox'));

        // AJAX処理を登録
        add_action('wp_ajax_kashiwazaki_fetch_related_posts', array($this, 'ajax_fetch_related_posts'));
        add_action('wp_ajax_kashiwazaki_clear_cache', array($this, 'ajax_clear_cache'));
        add_action('wp_ajax_kashiwazaki_reset_all_posts_to_defaults', array($this, 'ajax_reset_all_posts_to_defaults'));
        add_action('wp_ajax_kashiwazaki_enable_all_posts', array($this, 'ajax_enable_all_posts'));

        // 投稿タイプ別の設定画面（メニューに出ない画面）を開いている間も、メニューの現在地を示す
        add_filter('parent_file', array($this, 'highlight_menu'));

        add_action('wp_insert_post', array($this, 'enable_new_post'), 10, 3);
    }

    public function highlight_menu($parent_file) {
        global $plugin_page;
        if ($plugin_page === 'kashiwazaki-seo-related-posts-settings-post-type') {
            $plugin_page = 'kashiwazaki-seo-related-posts-settings';
            return $plugin_page;
        }
        return $parent_file;
    }

    /**
     * システムのデフォルト値を取得
     */
    private function get_system_defaults() {
        return array(
            'max_posts' => 5,
            'ai_candidate_buffer' => 20,
            'cache_lifetime' => 24,
            'display_method' => 'list',
            'color_theme' => 'blue',
            'heading_text' => '関連記事',
            'heading_tag' => 'h2',
            'insert_position' => 'after_content',
            'slider_items_desktop' => 3,
            'slider_items_tablet' => 2,
            'slider_items_mobile' => 1,
            'target_post_types' => array('post'),
            'filter_categories' => array(),
            'metabox_post_types' => array('post'),
            'search_methods' => array('tags', 'categories', 'directory', 'title', 'excerpt')
        );
    }

    /**
     * 画面に出す選択肢の名前
     */
    private function get_choices($key) {
        $choices = array(
            'display_method' => array('list' => 'リスト', 'grid' => 'グリッド', 'slider' => 'スライダー'),
            'insert_position' => array('before_content' => '記事の前', 'after_content' => '記事の後', 'after_first_paragraph' => '最初の段落の後'),
            'color_theme' => array('blue' => 'ブルー', 'orange' => 'オレンジ', 'green' => 'グリーン', 'purple' => 'パープル', 'red' => 'レッド', 'white' => 'ホワイト'),
        );
        return $choices[$key];
    }

    private function choice_label($key, $value) {
        $choices = $this->get_choices($key);
        return is_string($value) && isset($choices[$value]) ? $choices[$value] : $value;
    }

    /**
     * 送信された設定値を、画面で選べる範囲に直して返す（共通設定・投稿タイプ別のカスタム設定で共通）
     */
    private function read_posted_settings() {
        $defaults = $this->get_system_defaults();
        $post = wp_unslash($_POST);
        $number = function ($key, $min, $max) use ($post, $defaults) {
            return isset($post[$key]) && is_scalar($post[$key]) && $post[$key] !== '' ? max($min, min($max, absint($post[$key]))) : $defaults[$key];
        };
        $choice = function ($key) use ($post, $defaults) {
            return isset($post[$key]) && is_string($post[$key]) && array_key_exists($post[$key], $this->get_choices($key)) ? $post[$key] : $defaults[$key];
        };
        return array(
            'target_post_types' => $this->clean_post_types(isset($post['target_post_types']) ? $post['target_post_types'] : array()),
            'filter_categories' => isset($post['filter_categories']) && is_array($post['filter_categories']) ? array_values(array_filter(array_map('absint', $post['filter_categories']))) : array(),
            'max_posts' => $number('max_posts', 1, 20),
            'ai_candidate_buffer' => $number('ai_candidate_buffer', 5, 100),
            'cache_lifetime' => $number('cache_lifetime', 1, 8760),
            'display_method' => $choice('display_method'),
            'color_theme' => $choice('color_theme'),
            'heading_text' => isset($post['heading_text']) && is_string($post['heading_text']) ? kashiwazaki_seo_related_posts_sanitize_heading_text($post['heading_text']) : $defaults['heading_text'],
            'heading_tag' => isset($post['heading_tag']) ? kashiwazaki_seo_related_posts_sanitize_heading_tag($post['heading_tag']) : $defaults['heading_tag'],
            'insert_position' => $choice('insert_position'),
            'slider_items_desktop' => $number('slider_items_desktop', 1, 6),
            'slider_items_tablet' => $number('slider_items_tablet', 1, 4),
            'slider_items_mobile' => $number('slider_items_mobile', 1, 2),
        );
    }

    /**
     * 公開の投稿タイプだけを残す
     */
    private function clean_post_types($types) {
        $public = get_post_types(array('public' => true), 'names');
        $types = is_array($types) ? array_filter($types, 'is_string') : array();
        return array_values(array_intersect(array_map('sanitize_key', $types), $public));
    }

    /**
     * 「この記事で関連記事を表示する」が ON の公開記事の数（投稿タイプ => 件数）
     */
    private function count_enabled_posts() {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT p.post_type, COUNT(DISTINCT p.ID) AS total FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
             WHERE pm.meta_key = '_kashiwazaki_seo_related_posts_enabled' AND pm.meta_value = '1' AND p.post_status = 'publish'
             GROUP BY p.post_type"
        );
        return array_map('intval', wp_list_pluck($rows, 'total', 'post_type'));
    }

    /**
     * 選んだ関連記事を保存済みの公開記事の数（投稿タイプ => 件数）
     */
    private function count_cached_posts() {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.post_type, COUNT(DISTINCT p.ID) AS total FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
             WHERE pm.meta_key IN (%s, %s) AND p.post_status = 'publish'
             GROUP BY p.post_type",
            KashiwazakiSEORelatedPosts_RelatedPosts::CACHE_RESULTS,
            KashiwazakiSEORelatedPosts_RelatedPosts::CACHE_VARIANTS
        ));
        return array_map('intval', wp_list_pluck($rows, 'total', 'post_type'));
    }

    /**
     * サイトの時刻での日付
     */
    private function site_date($format, $timestamp) {
        return get_date_from_gmt(gmdate('Y-m-d H:i:s', $timestamp), $format);
    }

    private function tab_url($tab) {
        return admin_url('admin.php?page=kashiwazaki-seo-related-posts-settings&tab=' . $tab);
    }

    /**
     * 設定画面のタブ（投稿タイプ別の設定画面でも同じものを出す）
     */
    private function render_tabs($current_tab) {
        $tabs = array('api' => 'AIのAPI設定', 'common' => '共通設定', 'post_types' => '投稿タイプ別設定', 'guide' => '使い方');
        echo '<nav class="nav-tab-wrapper" aria-label="設定の切り替え">';
        foreach ($tabs as $tab => $label) {
            echo '<a href="' . esc_url($this->tab_url($tab)) . '" class="nav-tab' . ($tab === $current_tab ? ' nav-tab-active" aria-current="page' : '') . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    /**
     * 色を選ぶラジオボタン（見本つき）
     */
    private function render_color_radios($name, $current) {
        $colors = array('blue' => '#007cba', 'orange' => '#ff7f50', 'green' => '#27ae60', 'purple' => '#8e44ad', 'red' => '#e74c3c', 'white' => '#ffffff');
        echo '<fieldset class="ksrp-colors"><legend class="screen-reader-text">カラーテーマ</legend>';
        foreach ($this->get_choices('color_theme') as $value => $label) {
            echo '<label><input type="radio" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" ' . checked($current, $value, false) . ' /> ';
            echo '<span class="ksrp-swatch" style="background:' . esc_attr($colors[$value]) . '"></span> ' . esc_html($label) . '</label>';
        }
        echo '</fieldset>';
    }

    /**
     * 白い枠（設定のまとまり）の始まり
     */
    private function card_open($title, $note = '', $id = '') {
        echo '<section class="ksrp-card"' . ($id !== '' ? ' id="' . esc_attr($id) . '"' : '') . '><header class="ksrp-card-head"><h2>' . esc_html($title) . '</h2>';
        if ($note !== '') {
            echo '<p>' . esc_html($note) . '</p>';
        }
        echo '</header>';
    }

    /**
     * 投稿タイプ・カテゴリのチェック欄（見出しの横に「すべて選ぶ・外す・元に戻す」）
     */
    private function render_check_list($name, $title, $items, $checked) {
        ?>
        <fieldset class="ksrp-checks">
            <legend class="screen-reader-text"><?php echo esc_html($title); ?></legend>
            <div class="ksrp-checks-tools">
                <button type="button" class="button-link" data-ksrp-set="all">すべて選ぶ</button>
                <button type="button" class="button-link" data-ksrp-set="none">すべて外す</button>
                <button type="button" class="button-link" data-ksrp-set="reset">元に戻す</button>
            </div>
            <div class="ksrp-checks-list">
                <?php foreach ($items as $value => $item): ?>
                    <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[]" value="<?php echo esc_attr($value); ?>" <?php checked(in_array((string) $value, array_map('strval', $checked), true)); ?> /> <?php echo esc_html($item[0]); ?> <span class="ksrp-count"><?php echo esc_html(number_format($item[1])); ?></span></label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <?php
    }

    /**
     * 「選ぶ範囲」の欄（共通設定と、投稿タイプごとの設定で同じものを使う）
     */
    private function render_scope_card($types, $categories) {
        $type_items = array();
        foreach (get_post_types(array('public' => true), 'objects') as $type) {
            if ($type->name === 'attachment') { // 画像などのファイルは関連記事に出ない
                continue;
            }
            $counts = wp_count_posts($type->name);
            $type_items[$type->name] = array($type->label, isset($counts->publish) ? (int) $counts->publish : 0);
        }
        $category_items = array();
        foreach (get_categories(array('orderby' => 'name', 'order' => 'ASC', 'hide_empty' => false)) as $category) {
            $category_items[$category->term_id] = array($category->name, (int) $category->count);
        }
        $this->card_open('関連記事に選ぶ範囲', 'チェックした中から関連記事を選びます。数字は公開中の記事の数です。');
        ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">投稿タイプ<?php echo $this->help_tip("チェックした投稿タイプの記事だけが、関連記事に選ばれます。\nどの記事の下に出すかは、ここでは決まりません（投稿タイプ別設定で決めます）。"); ?></th>
                    <td><?php $this->render_check_list('target_post_types', '投稿タイプ', $type_items, (array) $types); ?></td>
                </tr>
                <tr>
                    <th scope="row">カテゴリ<?php echo $this->help_tip("特定のカテゴリだけから選びたいときにチェックします。\n1 つもチェックしなければ、すべてのカテゴリから選びます。"); ?></th>
                    <td>
                        <?php $this->render_check_list('filter_categories', 'カテゴリ', $category_items, (array) $categories); ?>
                        <p class="description">1 つも選ばなければ、すべてのカテゴリが対象です。</p>
                    </td>
                </tr>
            </table>
        </section>
        <?php
    }

    /**
     * 「見た目」の欄（共通設定と、投稿タイプごとの設定で同じものを使う）
     */
    private function render_display_card($v) {
        $shapes = array(
            'list' => '<path d="M6 9h52M6 20h52M6 31h52"/>',
            'grid' => '<path d="M6 6h15v12H6zM25 6h15v12H25zM44 6h15v12H44zM6 23h15v12H6zM25 23h15v12H25zM44 23h15v12H44z"/>',
            'slider' => '<path d="M14 8h16v25H14zM35 8h16v25H35zM9 16l-4 4.500 4 4.500M56 16l4 4.500-4 4.500"/>',
        );
        $this->card_open('見た目');
        ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">表示形式<?php echo $this->help_tip("リスト: 縦に 1 列で並べます。\nグリッド: カードを格子状に並べます。\nスライダー: 横にスライドさせて見せます。"); ?></th>
                    <td>
                        <fieldset class="ksrp-shapes">
                            <legend class="screen-reader-text">表示形式</legend>
                            <?php foreach (array('list' => 'リスト', 'grid' => 'グリッド', 'slider' => 'スライダー') as $value => $label): ?>
                                <label><input type="radio" name="display_method" value="<?php echo esc_attr($value); ?>" <?php checked($v['display_method'], $value); ?> /><svg viewBox="0 0 65 41" width="65" height="41" aria-hidden="true"><?php echo $shapes[$value]; ?></svg><span><?php echo esc_html($label); ?></span></label>
                            <?php endforeach; ?>
                        </fieldset>
                    </td>
                </tr>
                <tr class="ksrp-slider-row"<?php echo $v['display_method'] === 'slider' ? '' : ' hidden'; ?>>
                    <th scope="row">一度に見せる枚数<?php echo $this->help_tip("画面の幅が 1024px 以上はパソコン、768〜1023px はタブレット、それより狭いとスマホの数を使います。\nパソコン 1〜6、タブレット 1〜4、スマホ 1〜2。数が多いほど、1 枚の幅はせまくなります。"); ?></th>
                    <td class="ksrp-inline">
                        <?php foreach (array('desktop' => array('パソコン', 6), 'tablet' => array('タブレット', 4), 'mobile' => array('スマホ', 2)) as $device => $item): ?>
                            <label><?php echo esc_html($item[0]); ?> <input type="number" name="slider_items_<?php echo esc_attr($device); ?>" value="<?php echo esc_attr($v['slider_items_' . $device]); ?>" min="1" max="<?php echo esc_attr($item[1]); ?>" /></label>
                        <?php endforeach; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row">色<?php echo $this->help_tip("関連記事の見出しやボタンの色です。"); ?></th>
                    <td><?php $this->render_color_radios('color_theme', $v['color_theme']); ?></td>
                </tr>
                <tr>
                    <th scope="row"><label for="max_posts">表示する数</label><?php echo $this->help_tip("1 つの記事に並べる関連記事の数です（1〜20）。"); ?></th>
                    <td><input type="number" id="max_posts" name="max_posts" value="<?php echo esc_attr($v['max_posts']); ?>" min="1" max="20" /> 件</td>
                </tr>
                <tr>
                    <th scope="row"><label for="heading_text">見出し</label><?php echo $this->help_tip("関連記事の上に出す文字と、その HTML タグです。タグは記事の見出しの階層に合わせます（通常は H2）。"); ?></th>
                    <td class="ksrp-inline">
                        <input type="text" id="heading_text" name="heading_text" value="<?php echo esc_attr($v['heading_text']); ?>" class="regular-text" placeholder="空欄なら見出しを出しません" />
                        <select id="heading_tag" name="heading_tag" aria-label="見出しタグ">
                            <?php foreach (array('h2' => 'H2', 'h3' => 'H3', 'h4' => 'H4', 'div' => 'DIV') as $value => $label): ?>
                                <option value="<?php echo esc_attr($value); ?>" <?php selected($v['heading_tag'], $value); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="insert_position">出す場所</label><?php echo $this->help_tip("関連記事を、本文のどこに自動で入れるかです。"); ?></th>
                    <td>
                        <select id="insert_position" name="insert_position">
                            <?php foreach (array('before_content' => '記事の前', 'after_content' => '記事の後', 'after_first_paragraph' => '最初の段落の後') as $value => $label): ?>
                                <option value="<?php echo esc_attr($value); ?>" <?php selected($v['insert_position'], $value); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
            </table>
        </section>
        <?php
    }

    /**
     * 「選び直しと候補」の欄（共通設定と、投稿タイプごとの設定で同じものを使う）
     *
     * @param string $clear_form 保存した結果を消すフォームの ID
     */
    private function render_advanced_card($v, $cached, $clear_form) {
        $uses_gpt = $this->related_posts->get_selection_mode() !== 'embedding';
        $this->card_open('選び直しの間隔');
        ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="cache_lifetime">キャッシュ有効期限</label><?php echo $this->help_tip("選んだ関連記事を保存しておく時間です（1〜8760 時間）。過ぎると、次に記事が表示されたときに選び直します。\n短くすると新しい記事が早く出ます。長くすると選び直しの回数が減ります。"); ?></th>
                    <td class="ksrp-inline">
                        <span><input type="number" id="cache_lifetime" name="cache_lifetime" value="<?php echo esc_attr($v['cache_lifetime']); ?>" min="1" max="8760" /> 時間</span>
                        <span class="ksrp-muted">保存済み <?php echo esc_html(number_format($cached)); ?> 記事</span>
                        <button type="submit" form="<?php echo esc_attr($clear_form); ?>" class="button">キャッシュを消して選び直す</button>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="ai_candidate_buffer">GPT に渡す候補</label><?php echo $this->help_tip("GPT を使う選び方で、表示する数より何件多く候補を渡すかです（5〜100）。\n例: 表示 5 件・この値 20 なら、25 件の中から GPT が 5 件を選びます。"); ?></th>
                    <td>
                        表示する数 ＋ <input type="number" id="ai_candidate_buffer" name="ai_candidate_buffer" value="<?php echo esc_attr($v['ai_candidate_buffer']); ?>" min="5" max="100" /> 件
                        <?php if (!$uses_gpt): ?><span class="ksrp-muted">（今の選び方では使いません）</span><?php endif; ?>
                    </td>
                </tr>
            </table>
        </section>
        <?php
    }

    public function add_admin_menu() {
        // メインメニュー（基本設定ページを直接開く）
        add_menu_page(
            'Kashiwazaki SEO Related Posts',
            'Kashiwazaki SEO Related Posts',
            'manage_options',
            'kashiwazaki-seo-related-posts-settings',
            array($this, 'settings_page'),
            'dashicons-admin-generic',
            81
        );

        // 投稿タイプ別設定ページ（メニューには表示しない）
        // 親スラッグを '' で hidden submenu 化。WP コアが $title をセットしないため
        // load-{$hook} アクションで $GLOBALS['title'] を補完する（admin-header.php:41 strip_tags(null) 回避）。
        $hook = add_submenu_page(
            '',
            '投稿タイプ別設定',
            '投稿タイプ別設定',
            'manage_options',
            'kashiwazaki-seo-related-posts-settings-post-type',
            array($this, 'post_type_settings_page')
        );

        if ( $hook ) {
            add_action( "load-{$hook}", function () {
                $GLOBALS['title'] = '投稿タイプ別設定';
            } );
        }
    }

    public function settings_page() {
        // CSRF・権限の一元検証（全 POST 経路に適用）
        if (!empty($_POST)) {
            if (!current_user_can('manage_options')) {
                wp_die(esc_html__('この操作を行う権限がありません。', 'kashiwazaki-seo-related-posts'));
            }
            check_admin_referer('kashiwazaki_settings', 'kashiwazaki_settings_nonce');
        }

        // 保存処理
        if ($_POST && isset($_POST['save_api_settings'])) {
            $this->handle_save_api_settings();
        } elseif ($_POST && isset($_POST['delete_api_key'])) {
            $this->handle_delete_api_key();
        } elseif ($_POST && isset($_POST['save_common_settings'])) {
            $this->handle_save_common_settings();
        } elseif ($_POST && isset($_POST['reset_common_settings'])) {
            $this->handle_reset_common_settings();
        } elseif ($_POST && isset($_POST['clear_all_cache'])) {
            $this->handle_clear_all_cache();
        } elseif ($_POST && isset($_POST['save_metabox_settings'])) {
            $this->handle_save_metabox_settings();
        } elseif ($_POST && isset($_POST['reset_all_settings'])) {
            $this->handle_reset_all_settings();
        } elseif ($_POST && isset($_POST['save_post_type_settings'])) {
            $this->handle_save_post_type_settings();
        }

        // 現在のタブを取得
        $current_tab = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key($_GET['tab']) : 'common';
        if (!in_array($current_tab, array('api', 'common', 'post_types', 'guide'), true)) {
            $current_tab = 'common';
        }

        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        $api_key_set = kashiwazaki_seo_related_posts_get_api_key() !== '';
        $all_post_types = get_post_types(array('public' => true), 'objects');
        ?>
        <div class="wrap ksrp-wrap">
            <h1>Kashiwazaki SEO Related Posts</h1>

            <?php if (!$api_key_set && $current_tab !== 'api'): ?>
            <div class="notice notice-warning">
                <p><strong>APIキーが設定されていません。</strong>今は AI を使わず、タグ・カテゴリ・記事名の文字の一致で関連記事を選びます。意味の近さで選ぶには、<a href="<?php echo esc_url($this->tab_url('api')); ?>">AIのAPI設定</a>で OpenAI のAPIキーを入れてください。</p>
            </div>
            <?php endif; ?>

            <?php if ($current_tab !== 'guide' && !array_sum($this->count_enabled_posts())): ?>
            <div class="notice notice-info">
                <p><strong>関連記事を表示する記事が、まだ 1 件もありません。</strong><a href="<?php echo esc_url($this->tab_url('post_types')); ?>">投稿タイプ別設定</a>の「すべて有効化」でまとめて表示するか、記事の編集画面で「この記事で関連記事を表示する」にチェックを入れてください。手順は<a href="<?php echo esc_url($this->tab_url('guide')); ?>">使い方</a>にあります。</p>
            </div>
            <?php endif; ?>

            <?php $this->render_tabs($current_tab); ?>

            <?php if ($current_tab === 'api'): ?>
                <?php $this->render_api_settings_tab($options); ?>
            <?php elseif ($current_tab === 'common'): ?>
                <?php $this->render_common_settings_tab($options, $api_key_set, $all_post_types); ?>
            <?php elseif ($current_tab === 'post_types'): ?>
                <?php $this->render_post_type_settings_tab($options, $all_post_types); ?>
            <?php elseif ($current_tab === 'guide'): ?>
                <?php $this->render_guide_tab($options); ?>
            <?php endif; ?>
        </div>
        <?php
    }

    // AIのAPI設定タブのレンダリング
    private function render_api_settings_tab($options) {
        $test_message = '';
        $test_success = null;

        // APIキーのテスト（保存処理は settings_page() 側で済んでいる）
        if (isset($_POST['test_api'])) {
            $test_api_key = isset($_POST['api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['api_key']))) : '';
            if ($test_api_key === '') {
                $test_api_key = kashiwazaki_seo_related_posts_get_api_key();
            }
            $test_result = $this->api->test_api_key($test_api_key);
            $test_message = $test_result['message'];
            $test_success = $test_result['success'];
        }

        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        $api_key = kashiwazaki_seo_related_posts_get_api_key();
        $key_from_constant = kashiwazaki_seo_related_posts_api_key_from_constant();
        $masked_key = $api_key !== '' ? substr($api_key, 0, 3) . str_repeat('*', 8) . substr($api_key, -4) : '';
        $openai_model = isset($options['openai_model']) ? $options['openai_model'] : 'gpt-4o-mini';
        $selection_mode = $this->related_posts->get_selection_mode();
        $embedding_model = $this->embeddings->get_model();
        $available = $this->embeddings->get_available_models();
        $status = $this->embeddings->get_status();
        $model_ids = wp_list_pluck($available['models'], 'id');
        $chat_model_ids = wp_list_pluck($available['chat_models'], 'id');
        ?>

        <p class="ksrp-lead">OpenAI のAPIキーを入れると、AI が記事の内容を読み、意味の近い記事を選びます。</p>

        <form method="post">
            <?php wp_nonce_field('kashiwazaki_settings', 'kashiwazaki_settings_nonce'); ?>
            <input type="hidden" name="save_api_settings" value="1" />

            <?php $this->card_open('OpenAI との接続'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="openai_api_key">APIキー</label><?php echo $this->help_tip("OpenAI の APIキー（sk- で始まる文字列）です。\nデータベースには暗号化して保存し、画面には先頭と末尾の数文字だけを表示します。"); ?></th>
                        <td>
                            <?php if ($api_key !== ''): ?>
                                <div class="ksrp-inline">
                                    <span><span class="ksrp-state">設定済み</span> <code><?php echo esc_html($masked_key); ?></code></span>
                                    <button type="submit" form="ksrp-test-form" class="button">接続を確認</button>
                                    <?php if (!$key_from_constant): ?>
                                        <button type="button" class="button" id="ksrp-change-key" aria-expanded="false" aria-controls="ksrp-key-input">キーを変更</button>
                                        <button type="submit" form="kashiwazaki-delete-api-key-form" class="button button-link-delete" id="kashiwazaki-delete-api-key">保存済みのキーを削除</button>
                                    <?php endif; ?>
                                </div>
                            <?php elseif (kashiwazaki_seo_related_posts_api_key_undecryptable()): ?>
                                <p class="ksrp-ng">保存済みのAPIキーを復号できません（wp-config.php の認証用キー・ソルトが変わった可能性があります）。APIキーを入力し直してください。</p>
                            <?php endif; ?>
                            <?php if ($key_from_constant): ?>
                                <p class="description">wp-config.php の <code>KASHIWAZAKI_SEO_RELATED_POSTS_OPENAI_API_KEY</code> で設定されています。</p>
                            <?php else: ?>
                                <div id="ksrp-key-input"<?php echo $api_key !== '' ? ' hidden' : ''; ?>>
                                    <div class="ksrp-inline">
                                        <span class="ksrp-key">
                                            <input type="password" id="openai_api_key" name="openai_api_key" value="" autocomplete="new-password" placeholder="sk-..." class="regular-text" />
                                            <button type="button" id="toggle-api-key-visibility" aria-label="キーの表示・非表示を切り替え"><span class="dashicons dashicons-visibility"></span></button>
                                        </span>
                                        <?php if ($api_key === ''): ?>
                                            <button type="submit" form="ksrp-test-form" class="button">接続を確認</button>
                                        <?php endif; ?>
                                    </div>
                                    <p class="description"><?php echo $api_key !== '' ? '新しいキーを入れて、下の「API設定を保存」を押します。' : '<a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener noreferrer">OpenAI の画面でキーを作る</a>'; ?></p>
                                </div>
                            <?php endif; ?>
                            <?php if ($test_message): ?>
                                <p class="<?php echo $test_success ? 'ksrp-ok' : 'ksrp-ng'; ?>" role="status"><?php echo esc_html($test_message); ?></p>
                            <?php endif; ?>
                            <?php if (!$key_from_constant && $api_key === ''): ?>
                                <details class="ksrp-more">
                                    <summary>データベースに保存せずに使う</summary>
                                    <p>wp-config.php に <code>define('KASHIWAZAKI_SEO_RELATED_POSTS_OPENAI_API_KEY', 'sk-...');</code> と書きます。</p>
                                </details>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>
            </section>

            <?php $this->card_open('関連記事の選び方'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">選び方<?php echo $this->help_tip("意味の近さで選ぶ: 結果が毎回同じで、費用もほとんどかかりません。\n意味の近さ＋GPT: 選ぶたびに GPT の料金がかかります。\n従来の方式: タグ・カテゴリ・文字の一致で候補を集め、GPT が選びます。選ぶたびに料金がかかります。"); ?></th>
                        <td>
                            <fieldset class="ksrp-radios">
                                <legend class="screen-reader-text">関連記事の選び方</legend>
                                <?php foreach (array(
                                    'embedding' => array('意味の近さで選ぶ（推奨）', '費用はほとんどかかりません'),
                                    'embedding_gpt' => array('意味の近さで候補を絞り、GPT が最終的に選ぶ', '選ぶたびに GPT の料金がかかります'),
                                    'gpt' => array('従来の方式', 'タグ・カテゴリ・文字の一致で集めて、GPT が選びます'),
                                ) as $value => $item): ?>
                                    <label><input type="radio" name="selection_mode" value="<?php echo esc_attr($value); ?>" <?php checked($selection_mode, $value); ?> /> <?php echo esc_html($item[0]); ?> <span class="ksrp-muted"><?php echo esc_html($item[1]); ?></span></label>
                                <?php endforeach; ?>
                            </fieldset>
                        </td>
                    </tr>
                    <tr data-ksrp-modes="embedding embedding_gpt"<?php echo $selection_mode === 'gpt' ? ' hidden' : ''; ?>>
                        <th scope="row"><label for="embedding_model">Embedding モデル</label><?php echo $this->help_tip("記事を数値（ベクトル）に変える OpenAI のモデルです。通常は text-embedding-3-small のままで十分です。\nモデルを変えると、すべての記事のベクトルを作り直します。"); ?></th>
                        <td>
                            <div class="ksrp-inline">
                                <select name="embedding_model" id="embedding_model">
                                    <?php if (!in_array($embedding_model, $model_ids, true)): ?>
                                        <option value="<?php echo esc_attr($embedding_model); ?>" selected><?php echo esc_html($embedding_model); ?></option>
                                    <?php endif; ?>
                                    <?php foreach ($available['models'] as $model_item): ?>
                                        <option value="<?php echo esc_attr($model_item['id']); ?>" <?php selected($embedding_model, $model_item['id']); ?>><?php echo esc_html($model_item['id'] . ($model_item['id'] === KashiwazakiSEORelatedPosts_Embeddings::DEFAULT_MODEL ? '（推奨）' : '') . (!empty($model_item['shutdown_date']) ? '（' . $model_item['shutdown_date'] . ' 提供終了予定）' : '')); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="button kashiwazaki-refresh-models">一覧を更新</button>
                                <span class="kashiwazaki-refresh-models-status ksrp-muted" role="status"></span>
                            </div>
                        </td>
                    </tr>
                    <tr data-ksrp-modes="embedding_gpt gpt"<?php echo $selection_mode === 'embedding' ? ' hidden' : ''; ?>>
                        <th scope="row"><label for="openai_model">GPT モデル</label><?php echo $this->help_tip("関連記事を最終的に選ぶモデルです。\n保存するときに 1 回だけ試しに呼び出し、使えないモデルは保存しません。"); ?></th>
                        <td>
                            <div class="ksrp-inline">
                                <select name="openai_model" id="openai_model">
                                    <?php if (!in_array($openai_model, $chat_model_ids, true)): ?>
                                        <option value="<?php echo esc_attr($openai_model); ?>" selected><?php echo esc_html($openai_model); ?></option>
                                    <?php endif; ?>
                                    <?php foreach ($available['chat_models'] as $model_item): ?>
                                        <option value="<?php echo esc_attr($model_item['id']); ?>" <?php selected($openai_model, $model_item['id']); ?>><?php echo esc_html($model_item['id'] . (!empty($model_item['shutdown_date']) ? '（' . $model_item['shutdown_date'] . ' 提供終了予定）' : '')); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="button kashiwazaki-refresh-models">一覧を更新</button>
                                <span class="kashiwazaki-refresh-models-status ksrp-muted" role="status"></span>
                            </div>
                        </td>
                    </tr>
                    <?php if ($available['error'] !== '' && $api_key !== ''): ?>
                        <tr>
                            <th scope="row"></th>
                            <td><p class="ksrp-ng">モデル一覧を取得できませんでした: <?php echo esc_html($available['error']); ?></p></td>
                        </tr>
                    <?php endif; ?>
                    <tr data-ksrp-modes="embedding embedding_gpt"<?php echo $selection_mode === 'gpt' ? ' hidden' : ''; ?>>
                        <th scope="row">記事のベクトル<?php echo $this->help_tip("AI が記事を比べるためのデータです。作成済みの記事数 / 対象の公開記事数を表示します。\n記事を公開・更新すると自動で作られます。導入直後やモデルを変えた直後は、ボタンでまとめて作れます。"); ?></th>
                        <td>
                            <div class="ksrp-inline">
                                <span id="kashiwazaki-embedding-status"><?php echo esc_html(sprintf('%d / %d 件 作成済み', $status['embedded'], $status['total'])); ?></span>
                                <button type="button" class="button" id="kashiwazaki-embed-backfill" <?php disabled($api_key === ''); ?>>未作成の記事をまとめて作成</button>
                                <span id="kashiwazaki-embed-backfill-status" class="ksrp-muted" role="status"></span>
                            </div>
                        </td>
                    </tr>
                </table>
            </section>

            <div class="ksrp-button-group">
                <input type="submit" name="save_api_settings" class="button button-primary" value="API設定を保存" />
            </div>
        </form>

        <form method="post" id="ksrp-test-form">
            <?php wp_nonce_field('kashiwazaki_settings', 'kashiwazaki_settings_nonce'); ?>
            <input type="hidden" name="test_api" value="1" />
            <input type="hidden" name="api_key" value="" />
        </form>

        <?php if (!$key_from_constant && $api_key !== ''): ?>
            <!-- 保存済みのキーの削除（上のフォームの「保存済みのキーを削除」ボタンが form 属性でこのフォームを送る） -->
            <form method="post" id="kashiwazaki-delete-api-key-form">
                <?php wp_nonce_field('kashiwazaki_settings', 'kashiwazaki_settings_nonce'); ?>
                <input type="hidden" name="delete_api_key" value="1" />
            </form>
        <?php endif; ?>

        <script>
        jQuery(function ($) {
            var nonce = <?php echo wp_json_encode(wp_create_nonce('kashiwazaki_embedding_admin')); ?>;

            $('#kashiwazaki-delete-api-key-form').on('submit', function () {
                return window.confirm('保存済みの OpenAI APIキーを削除します。削除すると AI を使った関連記事の選定が止まり、文字の一致で選ぶようになります。よろしいですか？');
            });

            function fillSelect($select, models) {
                var current = $select.val();
                $select.empty();
                $.each(models, function (i, model) {
                    $('<option>').val(model.id).text(model.id + (model.shutdown_date ? '（' + model.shutdown_date + ' 提供終了予定）' : '')).appendTo($select);
                });
                if (current && $select.find('option').filter(function () { return this.value === current; }).length === 0) {
                    $('<option>').val(current).text(current).prependTo($select);
                }
                $select.val(current);
            }

            $('.kashiwazaki-refresh-models').on('click', function () {
                var $buttons = $('.kashiwazaki-refresh-models');
                var $status = $(this).siblings('.kashiwazaki-refresh-models-status');
                $('.kashiwazaki-refresh-models-status').text('');
                $buttons.prop('disabled', true);
                $status.text('取得中...');
                $.post(ajaxurl, { action: 'kashiwazaki_refresh_embedding_models', nonce: nonce })
                    .done(function (response) {
                        if (!response || !response.success) {
                            $status.text('取得できませんでした: ' + (response && response.data && response.data.message ? response.data.message : '不明なエラー'));
                            return;
                        }
                        fillSelect($('#embedding_model'), response.data.models);
                        fillSelect($('#openai_model'), response.data.chat_models);
                        $status.text('embedding ' + response.data.models.length + ' 件・GPT ' + response.data.chat_models.length + ' 件を取得しました（' + response.data.fetched_at + '）');
                    })
                    .fail(function () {
                        $status.text('通信に失敗しました');
                    })
                    .always(function () {
                        $buttons.prop('disabled', false);
                    });
            });

            $('#kashiwazaki-embed-backfill').on('click', function () {
                var $button = $(this);
                var $status = $('#kashiwazaki-embed-backfill-status');
                var created = 0;
                $button.prop('disabled', true);

                function step() {
                    $status.text('作成中...（今回 ' + created + ' 件）');
                    $.post(ajaxurl, { action: 'kashiwazaki_embedding_backfill', nonce: nonce })
                        .done(function (response) {
                            var data = response && response.data ? response.data : {};
                            if (data.status) {
                                $('#kashiwazaki-embedding-status').text(data.status.embedded + ' / ' + data.status.total + ' 件 作成済み');
                            }
                            if (!response || !response.success) {
                                $status.text('止まりました: ' + (data.message || '不明なエラー'));
                                $button.prop('disabled', false);
                                return;
                            }
                            created += data.created;
                            if (data.done) {
                                var rest = data.status ? data.status.total - data.status.embedded : 0;
                                $status.text('完了しました（今回 ' + created + ' 件）' + (rest > 0 ? '。残り ' + rest + ' 件は、本文が空か、OpenAI が受け付けなかった記事です。文字の一致で選びます' : ''));
                                $button.prop('disabled', false);
                                return;
                            }
                            step();
                        })
                        .fail(function () {
                            $status.text('通信に失敗しました');
                            $button.prop('disabled', false);
                        });
                }
                step();
            });
        });
        </script>

        <details class="ksrp-card ksrp-stats" id="ksrp-stats">
            <summary>OpenAI の呼び出し回数</summary>
            <?php
            $stat_logs = array();
            foreach (array('gpt', 'embedding') as $kind) {
                foreach (array('success', 'failure') as $type) {
                    $logs = get_option(KashiwazakiSEORelatedPosts_API::log_option($kind, $type), array());
                    $stat_logs[$kind][$type] = is_array($logs) ? $logs : array();
                }
            }
            $this->render_api_stats_table($stat_logs);

            // 今日を含む直近 30 日 (29 日前〜今日)
            $chart_dates = array();
            for ($i = 29; $i >= 0; $i--) {
                $chart_dates[] = $this->site_date('Y-m-d', time() - $i * DAY_IN_SECONDS);
            }
            $chart_series = array();
            foreach ($stat_logs as $kind => $types) {
                foreach ($types as $type => $logs) {
                    $daily = array_fill_keys($chart_dates, 0);
                    foreach ($logs as $timestamp) {
                        $date = $this->site_date('Y-m-d', (int) $timestamp);
                        if (isset($daily[$date])) {
                            $daily[$date]++;
                        }
                    }
                    $chart_series[$kind . '_' . $type] = array_values($daily);
                }
            }
            ?>
            <h3>直近30日間の推移</h3>
            <div class="ksrp-chart"><canvas id="api-usage-chart"></canvas></div>
            <p class="description">GPT は関連記事を選んだ回数、Embedding は記事のベクトルを作った回数です（最大 20 記事分を 1 回にまとめます）。モデル一覧の取得と接続の確認は数えません。1 年を過ぎた記録は自動で消します。</p>
        </details>

        <script>
        jQuery(function ($) {
            // 閉じている間はグラフの幅が決まらないため、開いたときに描く
            var drawn = false;
            $('#ksrp-stats').on('toggle', function () {
                if (!this.open || drawn) {
                    return;
                }
                drawn = true;
                var series = <?php echo wp_json_encode($chart_series); ?>;
                var line = function (label, data, color, dash) {
                    return { label: label, data: data, borderColor: color, backgroundColor: color, borderWidth: 2, borderDash: dash, pointRadius: 2, fill: false, tension: 0 };
                };
                new Chart(document.getElementById('api-usage-chart').getContext('2d'), {
                    type: 'line',
                    data: {
                        labels: <?php echo wp_json_encode(array_map(function ($date) { return str_replace('-', '/', substr($date, 5)); }, $chart_dates)); ?>,
                        datasets: [
                            line('GPT 成功', series.gpt_success, '#00a32a', []),
                            line('GPT 失敗', series.gpt_failure, '#d63638', []),
                            line('Embedding 成功', series.embedding_success, '#2271b1', [6, 4]),
                            line('Embedding 失敗', series.embedding_failure, '#dba617', [6, 4])
                        ]
                    },
                    options: {
                        responsive: true,
                        animation: false,
                        maintainAspectRatio: false,
                        plugins: { legend: { display: true, position: 'top' }, tooltip: { mode: 'index', intersect: false } },
                        scales: { y: { beginAtZero: true, ticks: { precision: 0 } }, x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 10 } } }
                    }
                });
            });

            $('#toggle-api-key-visibility').on('click', function () {
                var $input = $('#openai_api_key');
                var show = $input.attr('type') === 'password';
                $input.attr('type', show ? 'text' : 'password');
                $(this).find('.dashicons').toggleClass('dashicons-visibility', !show).toggleClass('dashicons-hidden', show);
            });

            $('#ksrp-change-key').on('click', function () {
                var open = $('#ksrp-key-input').prop('hidden');
                $('#ksrp-key-input').prop('hidden', !open);
                $(this).attr('aria-expanded', open ? 'true' : 'false').text(open ? '変更をやめる' : 'キーを変更');
                if (open) {
                    $('#openai_api_key').trigger('focus');
                } else {
                    $('#openai_api_key').val('');
                }
            });

            // 「接続を確認」は、入力中のキー（空欄なら保存済みのキー）で確かめる
            $('#ksrp-test-form').on('submit', function () {
                $(this).find('[name="api_key"]').val($('#openai_api_key').val() || '');
            });

            $('input[name="selection_mode"]').on('change', function () {
                var mode = this.value;
                $('[data-ksrp-modes]').each(function () {
                    this.hidden = $(this).data('ksrp-modes').split(' ').indexOf(mode) === -1;
                });
            });
        });
        </script>
        <?php
    }

    /**
     * 「?」アイコンのツールチップ（マウスを乗せる・キーボードで選ぶと説明が出る）
     *
     * @param string $text  説明文（改行は \n）
     * @param string $align 吹き出しを寄せる向き（left: 右へ伸びる / right: 左へ伸びる）
     */
    private function help_tip($text, $align = 'left') {
        $class = 'kashiwazaki-help' . ($align === 'right' ? ' kashiwazaki-help--right' : '');
        return '<span class="' . esc_attr($class) . '" tabindex="0" role="note" aria-label="' . esc_attr($text) . '" data-tip="' . esc_attr($text) . '">?</span>';
    }

    /**
     * 呼び出し回数の表（期間ごとの成功・失敗）
     */
    private function render_api_stats_table($stat_logs) {
        $now = time();
        $periods = array('直近24時間' => 86400, '直近1週間' => 604800, '直近1ヶ月' => 2592000, '直近1年' => 31536000);
        ?>
        <table class="widefat ksrp-stats-table">
            <thead>
                <tr><th rowspan="2">期間</th><th colspan="2">GPT（関連記事の選定）</th><th colspan="2">Embedding（ベクトルの作成）</th></tr>
                <tr><th>成功</th><th>失敗</th><th>成功</th><th>失敗</th></tr>
            </thead>
            <tbody>
                <?php foreach ($periods as $label => $seconds): ?>
                    <tr>
                        <th scope="row"><?php echo esc_html($label); ?></th>
                        <?php foreach ($stat_logs as $types): foreach ($types as $type => $logs):
                            $count = count(array_filter($logs, function ($timestamp) use ($now, $seconds) { return $now - (int) $timestamp <= $seconds; }));
                        ?>
                            <td<?php echo $type === 'failure' && $count > 0 ? ' class="ksrp-ng"' : ''; ?>><?php echo esc_html(number_format($count)); ?></td>
                        <?php endforeach; endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    // 共通設定タブのレンダリング
    private function render_common_settings_tab($options, $api_key_set, $all_post_types) {
        $v = array_merge($this->get_system_defaults(), array_filter($options, function ($value) { return $value !== null; }));
        ?>
        <p class="ksrp-lead">サイト全体の基本の設定です。どの記事に出すかは<a href="<?php echo esc_url($this->tab_url('post_types')); ?>">投稿タイプ別設定</a>で決めます。</p>

        <form method="post" id="common-settings-form">
            <?php wp_nonce_field('kashiwazaki_settings', 'kashiwazaki_settings_nonce'); ?>
            <input type="hidden" name="save_common_settings" value="1" />
            <?php
            $this->render_display_card($v);
            $this->render_scope_card($v['target_post_types'], $v['filter_categories']);
            $this->render_advanced_card($v, array_sum($this->count_cached_posts()), 'ksrp-clear-cache');
            ?>
            <div class="ksrp-button-group">
                <input type="submit" class="button button-primary" value="共通設定を保存" />
                <input type="submit" form="ksrp-reset-common" class="button" value="初期値にリセット" onclick="return confirm('このタブの設定を、すべて初期値に戻しますか？\n\nAPIキー・投稿タイプ別設定・記事ごとの設定はそのままです。');" />
            </div>
        </form>
        <form method="post" id="ksrp-reset-common">
            <?php wp_nonce_field('kashiwazaki_settings', 'kashiwazaki_settings_nonce'); ?>
            <input type="hidden" name="reset_common_settings" value="1" />
        </form>
        <form method="post" id="ksrp-clear-cache" onsubmit="return confirm('保存してある関連記事をすべて消しますか？\n\n次に記事が表示されたときに、今の設定で選び直します。');">
            <?php wp_nonce_field('kashiwazaki_settings', 'kashiwazaki_settings_nonce'); ?>
            <input type="hidden" name="clear_all_cache" value="1" />
        </form>
        <?php
    }

    // 使い方タブのレンダリング
    private function render_guide_tab($options) {
        $api_key_set = kashiwazaki_seo_related_posts_get_api_key() !== '';
        $uses_vectors = $this->embeddings->is_enabled();
        $status = $uses_vectors ? $this->embeddings->get_status() : array('total' => 0, 'embedded' => 0);
        $metabox_post_types = isset($options['metabox_post_types']) ? $options['metabox_post_types'] : array('post');
        $enabled_total = array_sum($this->count_enabled_posts());

        $steps = array(
            array(
                'done' => $api_key_set,
                'title' => 'OpenAI のAPIキーを入れる',
                'text' => 'AI が記事の内容を読み、意味の近い記事を選べるようになります。入れなくても、タグ・カテゴリ・記事名の文字の一致で選べます。',
                'state' => $api_key_set ? '設定済み' : '未設定（文字の一致で選びます）',
                'link' => $this->tab_url('api'),
                'label' => 'AIのAPI設定を開く',
            ),
            array(
                'done' => $uses_vectors && $status['total'] > 0 && $status['embedded'] >= $status['total'],
                'title' => '記事のベクトルを作る',
                'text' => 'AI が記事を比べるための準備です。「未作成の記事をまとめて作成」を押します。押さなくても、裏側で少しずつ作られます。',
                'state' => $uses_vectors ? sprintf('%d / %d 件 作成済み', $status['embedded'], $status['total']) : '今の選び方では使いません',
                'link' => $this->tab_url('api') . '#kashiwazaki-embedding-status',
                'label' => '作成状況を見る',
            ),
            array(
                'done' => !empty($options['target_post_types']),
                'title' => '共通設定で、件数と見た目を決める',
                'text' => '関連記事に選ぶ投稿タイプ・表示する数・リストやスライダーなどの形・色・見出しを決めて保存します。',
                'state' => !empty($options['target_post_types']) ? '保存済み' : '初期値のまま',
                'link' => $this->tab_url('common'),
                'label' => '共通設定を開く',
            ),
            array(
                'done' => !empty($metabox_post_types),
                'title' => '編集画面に設定欄を出す投稿タイプを選ぶ',
                'text' => 'チェックを入れた投稿タイプの編集画面に、関連記事の設定欄が出ます。',
                'state' => sprintf('%d 種類を選択中', count($metabox_post_types)),
                'link' => $this->tab_url('post_types'),
                'label' => '投稿タイプ別設定を開く',
            ),
            array(
                'done' => $enabled_total > 0,
                'title' => '関連記事を表示する記事を ON にする',
                'text' => 'ここまでの設定だけでは、記事に表示されません。投稿タイプ別設定の「すべて有効化」でまとめて ON にするか、記事の編集画面で 1 件ずつ ON にします（ブロックエディターでは、画面のいちばん下の「メタボックス」を開くと設定欄が出ます）。',
                'state' => sprintf('ON の公開記事 %s 件', number_format($enabled_total)),
                'link' => $this->tab_url('post_types'),
                'label' => 'まとめて ON にする',
            ),
        );
        ?>
        <div class="ksrp-panel">
            <h2>はじめての設定（5 つの手順）</h2>
            <p>上から順に進めると、記事の下に関連記事が出ます。終わった手順には ✅ が付きます。</p>
            <table class="widefat striped ksrp-steps">
                <thead><tr><th>手順</th><th>すること</th><th>今の状態</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($steps as $index => $step): ?>
                    <tr>
                        <td><strong><?php echo esc_html($index + 1); ?></strong></td>
                        <td><strong><?php echo esc_html($step['title']); ?></strong><br><?php echo esc_html($step['text']); ?></td>
                        <td><?php echo $step['done'] ? '✅' : '⬜'; ?> <?php echo esc_html($step['state']); ?></td>
                        <td><a class="button" href="<?php echo esc_url($step['link']); ?>"><?php echo esc_html($step['label']); ?></a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="ksrp-panel">
            <h2>ショートコード</h2>
            <p>本文の途中など、好きな場所に関連記事を出したいときに使います。自動で表示している記事では、二重に出ないように「この記事で関連記事を表示する」を OFF にしてください。</p>

            <h3>基本の書き方</h3>
            <p><code>[kashiwazaki_related_posts]</code></p>
            <p class="description">書かなかった項目は、その記事に使う設定（記事ごと → 投稿タイプ別 → 共通設定の順）の値になります。</p>

            <h3>指定できる項目</h3>
            <table class="widefat striped">
                <thead><tr><th>項目</th><th>説明</th><th>書かなかったとき</th></tr></thead>
                <tbody>
                <?php
                $params = array(
                    array('max_posts', '表示する記事の数（1〜20）', '設定の「表示する数」'),
                    array('template', '表示の形。list / grid / slider / card / minimal', 'list'),
                    array('title', '見出しの文字', '見出しを出さない'),
                    array('post_types', '関連記事に選ぶ投稿タイプ（カンマ区切り）', '設定の「投稿タイプ」'),
                    array('filter_categories', '選ぶカテゴリの ID かスラッグ（カンマ区切り）', '設定のカテゴリ'),
                    array('exclude', '出したくない記事の ID（カンマ区切り）', 'なし'),
                    array('use_ai', 'AI で選ぶか。true / false / auto', 'auto（APIキーがあれば AI を使う）'),
                    array('search_methods', 'AI を使わないときの手がかり。tags / categories / directory / title / excerpt', 'すべて'),
                    array('show_excerpt', '抜粋を出すか。true / false（grid・slider・card で有効）', 'true'),
                    array('show_thumbnail', '画像を出すか。true / false（grid・slider・card で有効）', 'true'),
                    array('show_date', '投稿日を出すか。true / false（minimal 以外で有効）', 'false'),
                    array('post_id', 'どの記事の関連記事を出すか（記事の ID）', '表示中の記事'),
                );
                foreach ($params as $param): ?>
                    <tr><td><code><?php echo esc_html($param[0]); ?></code></td><td><?php echo esc_html($param[1]); ?></td><td><?php echo esc_html($param[2]); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h3>使用例</h3>
            <p><code>[kashiwazaki_related_posts max_posts="6" template="grid" title="おすすめ記事"]</code></p>
        </div>

        <div class="ksrp-panel">
            <h2>サイドバーに出す</h2>
            <p>「外観」→「ウィジェット」で「Kashiwazaki SEO Related Posts」を追加すると、記事・固定ページのサイドバーなどに関連記事を出せます。</p>
        </div>

        <div class="ksrp-panel">
            <h2>全設定リセット</h2>
            <p>すべての設定を消して、プラグインを入れた直後の状態に戻します。APIキー・記事ごとの ON/OFF と設定・作成済みのベクトルも消えます。<strong>元に戻せません。</strong></p>
            <form method="post">
                <?php wp_nonce_field('kashiwazaki_settings', 'kashiwazaki_settings_nonce'); ?>
                <input type="hidden" name="reset_all_settings" value="1" />
                <input type="submit" class="button button-link-delete" value="全設定をリセット" onclick="return confirm('本当に全ての設定を削除しますか？この操作は取り消せません。');" /><?php echo $this->help_tip("すべての設定を初期値に戻します。APIキー、投稿タイプ別のカスタム設定、全記事の「関連記事を表示」の ON/OFF・記事ごとの設定・キャッシュ・記事のベクトルも消えます。取り消せません。"); ?>
            </form>
        </div>
        <?php
    }

    // 投稿タイプ別設定タブのレンダリング
    private function render_post_type_settings_tab($options, $all_post_types) {
        ?>
        <p class="ksrp-lead">「すべて有効化」を押すと、その投稿タイプの記事に関連記事が出ます。使う設定は、記事ごと → 投稿タイプ専用 → 共通設定の順に優先します。</p>

        <form method="post">
            <?php wp_nonce_field('kashiwazaki_settings', 'kashiwazaki_settings_nonce'); ?>
            <input type="hidden" name="save_metabox_settings" value="1" />
            <div class="ksrp-table-scroll">
            <table class="widefat striped ksrp-types">
                <thead>
                    <tr>
                        <th>投稿タイプ</th>
                        <th class="ksrp-center">編集画面に<br>設定欄を出す<?php echo $this->help_tip("チェックすると、この投稿タイプの編集画面に関連記事の設定欄が出ます。\n実際に記事に関連記事を出すかは、記事ごとの「この記事で関連記事を表示する」で決まります（まとめて ON にするには「すべて有効化」）。\nチェックを外しても、すでに ON の記事には出続けます。止めるには、先に「すべて無効化」を押してください。"); ?></th>
                        <th class="ksrp-center">新しい記事は<br>最初から ON<?php echo $this->help_tip("チェックすると、新しく記事を書くときに「この記事で関連記事を表示する」が最初から ON になります。\nすでにある記事の ON/OFF は変わりません。「編集画面に設定欄を出す」にチェックがある投稿タイプで使えます。"); ?></th>
                        <th class="ksrp-center">表示 ON<br>/ 公開記事<?php echo $this->help_tip("「この記事で関連記事を表示する」が ON の記事の数 / 公開中の記事の数です。ON の記事にだけ関連記事が出ます。"); ?></th>
                        <th class="ksrp-center">キャッシュ<br>のある記事<?php echo $this->help_tip("選んだ関連記事を保存してある記事の数です。\nキャッシュは記事が表示されたときに作られ、有効期限が過ぎると次の表示で作り直されます。"); ?></th>
                        <th>使う設定<?php echo $this->help_tip("カスタム設定: この投稿タイプ専用の設定を使います。\n共通設定: 共通設定タブの値を使います。\nどちらも、記事ごとに決めた設定があればそちらが優先されます。"); ?></th>
                        <th>操作<?php echo $this->help_tip("カスタム設定を作成・編集: この投稿タイプ専用の設定を開きます。\nすべて有効化・すべて無効化: この投稿タイプの全記事で「この記事で関連記事を表示する」を ON・OFF にします（ほかの設定は変えません）。\nすべて現在の設定値を反映: 記事ごとに決めた設定を消し、全記事をこの投稿タイプの現在の設定に合わせます。\nボタンは「編集画面に設定欄を出す」にチェックが入っている投稿タイプにだけ出ます。", 'right'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $metabox_post_types = isset($options['metabox_post_types']) ? $options['metabox_post_types'] : array('post');
                    $auto_types = isset($options['auto_enable_post_types']) && is_array($options['auto_enable_post_types']) ? $options['auto_enable_post_types'] : array();
                    $enabled_counts = $this->count_enabled_posts();
                    $cache_counts = $this->count_cached_posts();
                    $total_posts = 0;
                    foreach ($all_post_types as $post_type):
                        $name = $post_type->name;
                        $use_custom_settings = !empty($options['post_type_settings_' . $name]['use_custom_settings']);
                        $post_count = wp_count_posts($name);
                        $published_count = isset($post_count->publish) ? (int) $post_count->publish : 0;
                        $total_posts += $published_count;
                        $has_box = in_array($name, $metabox_post_types, true);
                    ?>
                    <tr>
                        <td>
                            <a href="<?php echo esc_url($name === 'attachment' ? admin_url('upload.php') : admin_url('edit.php?post_type=' . $name)); ?>"><strong><?php echo esc_html($post_type->label); ?></strong></a>
                            <small>(<?php echo esc_html($name); ?>)</small>
                        </td>
                        <td class="ksrp-center">
                            <input type="checkbox" name="metabox_post_types[]" value="<?php echo esc_attr($name); ?>" <?php checked($has_box); ?>
                                   class="metabox-post-type-checkbox" data-post-type="<?php echo esc_attr($name); ?>"
                                   aria-label="<?php echo esc_attr($post_type->label . 'の編集画面に設定欄を出す'); ?>" />
                        </td>
                        <td class="ksrp-center">
                            <input type="checkbox" name="auto_enable_post_types[]" value="<?php echo esc_attr($name); ?>" <?php checked($has_box && in_array($name, $auto_types, true)); ?> <?php disabled(!$has_box); ?>
                                   class="ksrp-auto-enable" data-post-type="<?php echo esc_attr($name); ?>"
                                   aria-label="<?php echo esc_attr($post_type->label . 'の新しい記事は最初から ON'); ?>" />
                        </td>
                        <td class="ksrp-center"><strong><?php echo esc_html(number_format(isset($enabled_counts[$name]) ? $enabled_counts[$name] : 0)); ?></strong> / <?php echo esc_html(number_format($published_count)); ?></td>
                        <td class="ksrp-center"><?php echo esc_html(number_format(isset($cache_counts[$name]) ? $cache_counts[$name] : 0)); ?></td>
                        <td><?php echo $use_custom_settings ? '<strong>カスタム設定</strong>' : '共通設定'; ?></td>
                        <td>
                            <?php // 操作ボタンは「編集画面に設定欄を出す」にチェックが入っている投稿タイプだけに出す（チェックを変えるとすぐ切り替わる） ?>
                            <span class="kashiwazaki-pt-actions" data-post-type="<?php echo esc_attr($name); ?>"<?php echo $has_box ? '' : ' style="display: none;"'; ?>>
                                <a href="<?php echo esc_url(admin_url('admin.php?page=kashiwazaki-seo-related-posts-settings-post-type&post_type=' . $name)); ?>" class="button button-small"><?php echo $use_custom_settings ? 'カスタム設定を編集' : 'カスタム設定を作成'; ?></a>
                                <?php if ($published_count > 0): ?>
                                    <button type="button" class="button button-small ksrp-button-on kashiwazaki-enable-all-posts" data-enabled="1" data-post-type="<?php echo esc_attr($name); ?>" data-post-type-label="<?php echo esc_attr($post_type->label); ?>">すべて有効化</button>
                                    <button type="button" class="button button-small kashiwazaki-enable-all-posts" data-enabled="0" data-post-type="<?php echo esc_attr($name); ?>" data-post-type-label="<?php echo esc_attr($post_type->label); ?>">すべて無効化</button>
                                    <button type="button" class="button button-small ksrp-button-danger kashiwazaki-apply-defaults-all-posts" data-post-type="<?php echo esc_attr($name); ?>" data-post-type-label="<?php echo esc_attr($post_type->label); ?>">すべて現在の設定値を反映</button>
                                <?php endif; ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th>合計</th>
                        <th class="ksrp-center">
                            <button type="button" class="button-link ksrp-check-all" data-checked="1">全チェック</button>
                            <button type="button" class="button-link ksrp-check-all" data-checked="0">全解除</button>
                        </th>
                        <th></th>
                        <th class="ksrp-center"><strong><?php echo esc_html(number_format(array_sum($enabled_counts))); ?></strong> / <?php echo esc_html(number_format($total_posts)); ?></th>
                        <th class="ksrp-center"><?php echo esc_html(number_format(array_sum($cache_counts))); ?></th>
                        <th colspan="2"></th>
                    </tr>
                </tfoot>
            </table>
            </div>
            <p class="submit">
                <input type="submit" class="button button-primary" value="表の設定を保存" />
                <span class="description" style="margin-left: 8px;">チェックを変えたあとに押します。「操作」のボタンは、押すとすぐに実行されます。</span>
            </p>
        </form>

        <script type="text/javascript">
        jQuery(document).ready(function($) {
            // 表のチェックを変えたまま操作ボタンを押すと、画面の読み直しで変更が消えるため、先に保存してもらう
            var tableChanged = false;
            $('.ksrp-types').on('change', 'input[type="checkbox"]', function() { tableChanged = true; });
            document.querySelector('.ksrp-types').addEventListener('click', function(event) {
                if (tableChanged && event.target.closest('.kashiwazaki-pt-actions')) {
                    event.preventDefault();
                    event.stopPropagation();
                    alert('表のチェックを変えたままです。先に「表の設定を保存」を押してください。');
                }
            }, true);

            // すべて有効化・すべて無効化ボタンの処理
            $('.kashiwazaki-enable-all-posts').on('click', function() {
                var $button = $(this);
                var on = String($button.data('enabled')) === '1';
                var label = $button.data('post-type-label');
                var originalText = $button.text();

                if (!confirm(on
                    ? '「' + label + '」のすべての記事で、関連記事を表示する（ON）にしますか？\n\n記事ごとに OFF にしていたものも ON になります。戻すときは「すべて無効化」を使います。'
                    : '「' + label + '」のすべての記事で、関連記事を表示しない（OFF）にしますか？\n\n記事ごとに ON にしていたものも OFF になります。記事ごとの件数や色の設定は残ります。戻すときは「すべて有効化」を使います。')) {
                    return;
                }

                $button.prop('disabled', true).text('処理中...');

                $.post(ajaxurl, {
                    action: 'kashiwazaki_enable_all_posts',
                    post_type: $button.data('post-type'),
                    enabled: on ? '1' : '0',
                    nonce: '<?php echo esc_js(wp_create_nonce('kashiwazaki_admin_action')); ?>'
                }).done(function(response) {
                    if (response && response.success) {
                        alert(response.data.message);
                        location.reload();
                    } else {
                        alert('エラー: ' + (response && response.data ? response.data : '不明なエラー'));
                    }
                }).fail(function() {
                    alert('通信エラーが発生しました。');
                }).always(function() {
                    $button.prop('disabled', false).text(originalText);
                });
            });

            // すべて現在の設定値を反映ボタンの処理（記事ごとに保存された設定を消して、投稿タイプの現在の設定に合わせる）
            $('.kashiwazaki-apply-defaults-all-posts').on('click', function() {
                var $button = $(this);
                var postType = $button.data('post-type');
                var postTypeLabel = $button.data('post-type-label');
                var originalText = $button.text();

                if (!confirm('「' + postTypeLabel + '」のすべての記事で、記事ごとに保存されている関連記事の設定（選ぶ投稿タイプ・表示件数・表示形式・色・見出しなど）を消し、この投稿タイプの現在の設定に合わせますか？\n\n「この記事で関連記事を表示する」の ON/OFF はそのままです。関連記事のキャッシュも消え、次に記事が表示されたときに作り直されます。\n\nこの操作は取り消せません。')) {
                    return;
                }

                $button.prop('disabled', true).text('処理中...');

                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'kashiwazaki_reset_all_posts_to_defaults',
                        post_type: postType,
                        nonce: kashiwazaki_related_posts_ajax.nonce
                    },
                    success: function(response) {
                        if (response.success) {
                            alert(response.data.message);
                            location.reload();
                        } else {
                            alert('エラー: ' + response.data);
                        }
                    },
                    error: function() {
                        alert('通信エラーが発生しました。');
                    },
                    complete: function() {
                        $button.prop('disabled', false).text(originalText);
                    }
                });
            });

            // チェックボックスの変更を監視して、ボタンの表示を動的に変更
            $('.ksrp-check-all').on('click', function() {
                $('.metabox-post-type-checkbox').prop('checked', String($(this).data('checked')) === '1').trigger('change');
            });

            $('.metabox-post-type-checkbox').on('change', function() {
                var $checkbox = $(this);
                var postType = $checkbox.data('post-type');
                var $actions = $('.kashiwazaki-pt-actions[data-post-type="' + postType + '"]');

                if ($checkbox.is(':checked')) {
                    $actions.show();
                } else {
                    $actions.hide();
                }
                $('.ksrp-auto-enable[data-post-type="' + postType + '"]').prop('disabled', !$checkbox.is(':checked'));
            });
        });
        </script>
        <?php
    }

    // 保存済みの APIキーの削除（確認ダイアログ付きの「削除」ボタンから）
    public function handle_delete_api_key() {
        if (kashiwazaki_seo_related_posts_api_key_from_constant()) {
            echo '<div class="notice notice-warning"><p>APIキーは wp-config.php の定数で設定されているため、この画面からは削除できません。</p></div>';
            return;
        }
        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        if (!is_array($options)) {
            $options = array();
        }
        unset($options['openai_api_key']);
        update_option('kashiwazaki_seo_related_posts_options', $options);
        echo '<div class="notice notice-success"><p>保存済みの OpenAI APIキーを削除しました。</p></div>';
    }

    // API設定の保存処理
    public function handle_save_api_settings() {
        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        if (!is_array($options)) {
            $options = array();
        }
        $old_mode = $this->related_posts->get_selection_mode();
        $old_embedding_model = $this->embeddings->get_model();

        // OpenAI APIキー（空欄なら変更しない。wp-config.php の定数で設定されているときは保存しない）
        $new_key = '';
        if (!kashiwazaki_seo_related_posts_api_key_from_constant()) {
            $new_key = isset($_POST['openai_api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['openai_api_key']))) : '';
            if ($new_key !== '') {
                // データベースには暗号化して保存する（暗号化できなければ保存しない）
                $encrypted = kashiwazaki_seo_related_posts_encrypt_secret($new_key);
                if (is_wp_error($encrypted)) {
                    echo '<div class="notice notice-error"><p>' . esc_html($encrypted->get_error_message()) . '</p></div>';
                    $new_key = '';
                } else {
                    $options['openai_api_key'] = $encrypted;
                }
            }
        }

        // GPT モデル（OpenAI から取得した一覧にあり、試しに呼び出して使えたものだけ。変えていなければ確かめない）
        $current_chat_model = (isset($options['openai_model']) && KashiwazakiSEORelatedPosts_Embeddings::is_valid_model_id($options['openai_model'])) ? $options['openai_model'] : 'gpt-4o-mini';
        $chat_model = isset($_POST['openai_model']) ? sanitize_text_field(wp_unslash($_POST['openai_model'])) : $current_chat_model;
        $options['openai_model'] = $current_chat_model;
        if ($chat_model !== $current_chat_model) {
            $effective_key = $new_key !== '' ? $new_key : kashiwazaki_seo_related_posts_get_api_key();
            if (!KashiwazakiSEORelatedPosts_Embeddings::is_valid_model_id($chat_model) || !$this->embeddings->is_known_chat_model($chat_model)) {
                echo '<div class="notice notice-error"><p>' . esc_html('GPT モデル「' . $chat_model . '」は OpenAI の一覧にないため保存しませんでした。') . '</p></div>';
            } elseif ($effective_key === '') {
                echo '<div class="notice notice-error"><p>GPT モデルを変えるには OpenAI APIキーが必要です（試しに呼び出して使えるか確かめるため）。</p></div>';
            } else {
                $tested = $this->api->test_chat_model($effective_key, $chat_model);
                if (is_wp_error($tested)) {
                    echo '<div class="notice notice-error"><p>' . esc_html('GPT モデル「' . $chat_model . '」は関連記事の選定に使えなかったため保存しませんでした（' . $tested->get_error_message() . '）。') . '</p></div>';
                } else {
                    $options['openai_model'] = $chat_model;
                }
            }
        }

        // 関連記事の選び方
        $mode = isset($_POST['selection_mode']) ? sanitize_key(wp_unslash($_POST['selection_mode'])) : 'embedding';
        $options['selection_mode'] = in_array($mode, array('embedding', 'embedding_gpt', 'gpt'), true) ? $mode : 'embedding';

        // Embedding モデル（OpenAI から取得した一覧にあるものだけ）
        $embedding_model = isset($_POST['embedding_model']) ? sanitize_text_field(wp_unslash($_POST['embedding_model'])) : '';
        if (KashiwazakiSEORelatedPosts_Embeddings::is_valid_model_id($embedding_model) && $this->embeddings->is_known_model($embedding_model)) {
            $options['embedding_model'] = $embedding_model;
        } elseif (!isset($options['embedding_model'])) {
            $options['embedding_model'] = KashiwazakiSEORelatedPosts_Embeddings::DEFAULT_MODEL;
        }

        // OpenRouter 時代の設定は持たない
        foreach (array('openrouter_api_key', 'api_key', 'api_provider', 'model') as $legacy_key) {
            unset($options[$legacy_key]);
        }

        update_option('kashiwazaki_seo_related_posts_options', $options);

        // 選び方・モデルが変わったら、古い方法で作った関連記事のキャッシュを消す
        if ($old_mode !== $options['selection_mode'] || $old_embedding_model !== $options['embedding_model']) {
            KashiwazakiSEORelatedPosts_RelatedPosts::clear_all_caches();
        }

        if ($this->embeddings->is_enabled()) {
            $this->embeddings->schedule_backfill();
        }

        echo '<div class="notice notice-success"><p>API設定を保存しました。</p></div>';
    }

    // メタボックス表示設定の保存処理
    public function handle_save_metabox_settings() {
        $options = get_option('kashiwazaki_seo_related_posts_options', array());

        $options['metabox_post_types'] = $this->clean_post_types(isset($_POST['metabox_post_types']) ? wp_unslash($_POST['metabox_post_types']) : array());
        $options['auto_enable_post_types'] = array_values(array_intersect(
            $this->clean_post_types(isset($_POST['auto_enable_post_types']) ? wp_unslash($_POST['auto_enable_post_types']) : array()),
            $options['metabox_post_types']
        ));

        update_option('kashiwazaki_seo_related_posts_options', $options);

        echo '<div class="notice notice-success"><p>投稿タイプ別設定を保存しました。</p></div>';
    }

    // 共通設定の保存処理
    public function handle_save_common_settings() {
        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        $settings = $this->read_posted_settings();
        $no_types = empty($settings['target_post_types']);
        if ($no_types) {
            // 1 つも選ばれていないと候補が 0 件になるため、初期値に戻して知らせる
            $settings['target_post_types'] = array('post');
        }

        $options = array_merge(is_array($options) ? $options : array(), $settings);
        $options['search_methods'] = array('tags', 'categories', 'directory', 'title', 'excerpt');
        update_option('kashiwazaki_seo_related_posts_options', $options);

        echo '<div class="notice notice-success"><p>共通設定を保存しました。</p></div>';
        if ($no_types) {
            echo '<div class="notice notice-warning"><p>「関連記事に選ぶ範囲」の投稿タイプが 1 つも選ばれていなかったため、「投稿」にチェックを入れて保存しました。</p></div>';
        }
    }

    public function handle_reset_all_settings() {
        global $wpdb;

        // システムデフォルトを取得
        $defaults = $this->get_system_defaults();

        // 完全にデフォルト値で上書き（APIキーも削除）
        update_option('kashiwazaki_seo_related_posts_options', $defaults);

        // 全ての投稿から関連記事のカスタムフィールドを削除
        $meta_keys = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
            $wpdb->esc_like('_kashiwazaki_seo_related_posts_') . '%'
        ));
        foreach ($meta_keys as $meta_key) {
            delete_post_meta_by_key($meta_key);
        }

        echo '<div class="notice notice-success"><p>すべての設定を初期値に戻しました。AI で選ぶには、APIキーをもう一度入れてください。</p></div>';
    }

    // 共通設定を初期値にリセット
    public function handle_reset_common_settings() {
        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        $defaults = $this->get_system_defaults();
        unset($defaults['metabox_post_types']); // 投稿タイプ別設定タブの項目
        update_option('kashiwazaki_seo_related_posts_options', array_merge(is_array($options) ? $options : array(), $defaults));

        echo '<div class="notice notice-success is-dismissible"><p>共通設定を初期値に戻しました。APIキー・投稿タイプ別設定・記事ごとの設定はそのままです。</p></div>';
    }

    // 全キャッシュをクリア
    public function handle_clear_all_cache() {
        $count = KashiwazakiSEORelatedPosts_RelatedPosts::clear_all_caches();
        echo '<div class="notice notice-success is-dismissible"><p>すべての関連記事キャッシュを消しました（' . intval($count) . ' 件の記事）。次に記事が表示されたときに選び直します。</p></div>';
    }

    // 投稿タイプ別設定を共通設定の値にリセット
    public function handle_reset_post_type_settings() {
        $post_type = isset($_POST['post_type']) ? sanitize_key(wp_unslash($_POST['post_type'])) : '';

        // 投稿タイプの検証
        if (!post_type_exists($post_type)) {
            echo '<div class="notice notice-error"><p>無効な投稿タイプです。</p></div>';
            return;
        }

        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        $pt_settings_key = 'post_type_settings_' . $post_type;

        // 投稿タイプ別設定を削除（共通設定を使うようにする）
        if (isset($options[$pt_settings_key])) {
            unset($options[$pt_settings_key]);
            update_option('kashiwazaki_seo_related_posts_options', $options);
        }

        echo '<div class="notice notice-success"><p>この投稿タイプのカスタム設定を消しました。共通設定を使います。</p></div>';
    }

    // 投稿タイプ別キャッシュをクリア
    public function handle_clear_post_type_cache() {
        global $wpdb;

        $post_type = isset($_POST['post_type']) ? sanitize_key(wp_unslash($_POST['post_type'])) : '';

        // 投稿タイプの検証
        if (!post_type_exists($post_type)) {
            echo '<div class="notice notice-error"><p>無効な投稿タイプです。</p></div>';
            return;
        }

        // この投稿タイプの、キャッシュのある記事から消す
        $keys = KashiwazakiSEORelatedPosts_RelatedPosts::cache_keys();
        $post_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
             WHERE p.post_type = %s AND pm.meta_key IN (" . implode(',', array_fill(0, count($keys), '%s')) . ")",
            array_merge(array($post_type), $keys)
        ));
        foreach ($post_ids as $post_id) {
            KashiwazakiSEORelatedPosts_RelatedPosts::clear_cache((int) $post_id);
        }

        $post_type_obj = get_post_type_object($post_type);
        $post_type_label = $post_type_obj ? $post_type_obj->label : $post_type;

        echo '<div class="notice notice-success is-dismissible"><p>「' . esc_html($post_type_label) . '」の関連記事キャッシュを消しました（' . count($post_ids) . ' 件の記事）。次に記事が表示されたときに選び直します。</p></div>';
    }

    public function post_type_settings_page() {
        // CSRF・権限の一元検証（全 POST 経路に適用）
        if (!empty($_POST)) {
            if (!current_user_can('manage_options')) {
                wp_die(esc_html__('この操作を行う権限がありません。', 'kashiwazaki-seo-related-posts'));
            }
            check_admin_referer('kashiwazaki_settings', 'kashiwazaki_settings_nonce');
        }

        // 保存処理
        if (isset($_POST['save_post_type_settings']) && isset($_POST['post_type'])) {
            $this->handle_save_post_type_settings();
        } elseif (isset($_POST['reset_post_type_settings']) && isset($_POST['post_type'])) {
            $this->handle_reset_post_type_settings();
        } elseif (isset($_POST['clear_post_type_cache']) && isset($_POST['post_type'])) {
            $this->handle_clear_post_type_cache();
        }

        // 投稿タイプの取得
        $post_type_name = isset($_GET['post_type']) ? sanitize_text_field($_GET['post_type']) : '';
        if (empty($post_type_name)) {
            echo '<div class="wrap"><h1>エラー</h1><p>投稿タイプが指定されていません。</p></div>';
            return;
        }

        $post_type_obj = get_post_type_object($post_type_name);
        if (!$post_type_obj) {
            echo '<div class="wrap"><h1>エラー</h1><p>無効な投稿タイプです。</p></div>';
            return;
        }

        // オプション取得
        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        $pt_settings_key = 'post_type_settings_' . $post_type_name;
        $pt_settings = isset($options[$pt_settings_key]) ? $options[$pt_settings_key] : array();

        // 設定モード（共通設定を使うか個別設定を使うか）
        $use_custom_settings = isset($pt_settings['use_custom_settings']) ? $pt_settings['use_custom_settings'] : false;

        // 共通設定の値（無い項目は初期値）と、この投稿タイプの値（無い項目は共通設定の値）
        $common = array_merge($this->get_system_defaults(), array_filter($options, function ($value) { return $value !== null; }));
        $v = array_merge($common, array_filter($pt_settings, function ($value) { return $value !== null; }));
        if (!$use_custom_settings) {
            $v['filter_categories'] = $common['filter_categories'];
        } elseif (!isset($pt_settings['filter_categories'])) {
            $v['filter_categories'] = array();
        }

        $all_post_types = get_post_types(array('public' => true), 'objects');
        $type_labels = array();
        foreach ((array) $common['target_post_types'] as $type_name) {
            if (isset($all_post_types[$type_name])) {
                $type_labels[] = $all_post_types[$type_name]->label;
            }
        }
        $summary = array(
            '表示形式' => $this->choice_label('display_method', $common['display_method']),
            '色' => $this->choice_label('color_theme', $common['color_theme']),
            '表示する数' => $common['max_posts'] . ' 件',
            '見出し' => $common['heading_text'] !== '' ? html_entity_decode($common['heading_text'], ENT_QUOTES, 'UTF-8') . '（' . strtoupper(kashiwazaki_seo_related_posts_sanitize_heading_tag($common['heading_tag'])) . '）' : 'なし',
            '出す場所' => $this->choice_label('insert_position', $common['insert_position']),
            '選ぶ投稿タイプ' => implode('、', $type_labels),
            'キャッシュ有効期限' => $common['cache_lifetime'] . ' 時間',
        );
        $cache_counts = $this->count_cached_posts();
        ?>
        <div class="wrap ksrp-wrap">
            <h1>Kashiwazaki SEO Related Posts</h1>
            <?php $this->render_tabs('post_types'); ?>
            <p class="ksrp-lead"><a href="<?php echo esc_url($this->tab_url('post_types')); ?>">投稿タイプ別設定</a> › <strong><?php echo esc_html($post_type_obj->label); ?></strong> <span class="ksrp-muted"><?php echo esc_html($post_type_name); ?></span></p>

            <form method="post">
                <?php wp_nonce_field('kashiwazaki_settings', 'kashiwazaki_settings_nonce'); ?>
                <input type="hidden" name="post_type" value="<?php echo esc_attr($post_type_name); ?>" />
                <input type="hidden" name="save_post_type_settings" value="1" />

                <?php $this->card_open('「' . $post_type_obj->label . '」で使う設定'); ?>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row">設定モード<?php echo $this->help_tip("どちらでも、記事ごとに決めた設定があればそちらが優先されます。"); ?></th>
                            <td>
                                <fieldset class="ksrp-radios">
                                    <legend class="screen-reader-text">設定モード</legend>
                                    <label><input type="radio" name="use_custom_settings" value="0" <?php checked(!$use_custom_settings); ?> id="use_common_settings" /> 共通設定を使用</label>
                                    <label><input type="radio" name="use_custom_settings" value="1" <?php checked($use_custom_settings); ?> id="use_custom_settings" /> この投稿タイプ専用の設定を使用</label>
                                </fieldset>
                            </td>
                        </tr>
                    </table>
                </section>

                <div id="common_settings_info"<?php echo $use_custom_settings ? ' hidden' : ''; ?>>
                    <?php $this->card_open('今の共通設定の値'); ?>
                        <table class="form-table" role="presentation">
                            <?php foreach ($summary as $label => $value): ?>
                                <tr><th scope="row"><?php echo esc_html($label); ?></th><td><?php echo esc_html($value); ?></td></tr>
                            <?php endforeach; ?>
                        </table>
                        <p class="ksrp-card-foot"><a href="<?php echo esc_url($this->tab_url('common')); ?>">共通設定を開く</a></p>
                    </section>
                </div>

                <div id="custom_settings_section"<?php echo $use_custom_settings ? '' : ' hidden'; ?>>
                    <?php
                    $this->render_display_card($v);
                    $this->render_scope_card($v['target_post_types'], $v['filter_categories']);
                    $this->render_advanced_card($v, isset($cache_counts[$post_type_name]) ? $cache_counts[$post_type_name] : 0, 'ksrp-clear-cache');
                    ?>
                </div>

                <div class="ksrp-button-group">
                    <input type="submit" class="button button-primary" value="設定を保存" />
                    <?php if ($pt_settings): ?>
                        <input type="submit" form="ksrp-reset-type" class="button" value="カスタム設定を削除" onclick="return confirm('この投稿タイプのカスタム設定を消して、共通設定を使うように戻しますか？');" />
                    <?php endif; ?>
                </div>
            </form>
            <form method="post" id="ksrp-reset-type">
                <?php wp_nonce_field('kashiwazaki_settings', 'kashiwazaki_settings_nonce'); ?>
                <input type="hidden" name="post_type" value="<?php echo esc_attr($post_type_name); ?>" />
                <input type="hidden" name="reset_post_type_settings" value="1" />
            </form>
            <form method="post" id="ksrp-clear-cache" onsubmit="return confirm('この投稿タイプで保存してある関連記事をすべて消しますか？\n\n次に記事が表示されたときに、今の設定で選び直します。');">
                <?php wp_nonce_field('kashiwazaki_settings', 'kashiwazaki_settings_nonce'); ?>
                <input type="hidden" name="post_type" value="<?php echo esc_attr($post_type_name); ?>" />
                <input type="hidden" name="clear_post_type_cache" value="1" />
            </form>
        </div>
        <?php
    }


    public function handle_save_post_type_settings() {
        $post_type = isset($_POST['post_type']) ? sanitize_key(wp_unslash($_POST['post_type'])) : '';

        // 投稿タイプの検証
        if (!post_type_exists($post_type)) {
            echo '<div class="notice notice-error"><p>無効な投稿タイプです。</p></div>';
            return;
        }

        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        $pt_settings_key = 'post_type_settings_' . $post_type;

        $use_custom_settings = isset($_POST['use_custom_settings']) && $_POST['use_custom_settings'] === '1';
        $settings = $this->read_posted_settings();
        $no_types = $use_custom_settings && empty($settings['target_post_types']);

        $options[$pt_settings_key] = array_merge(array('use_custom_settings' => $use_custom_settings), $settings);
        update_option('kashiwazaki_seo_related_posts_options', $options);

        echo '<div class="notice notice-success"><p>' . ($use_custom_settings ? 'この投稿タイプのカスタム設定を保存しました。' : '共通設定を使うように保存しました。') . '</p></div>';
        if ($no_types) {
            echo '<div class="notice notice-warning"><p>「関連記事に選ぶ範囲」の投稿タイプが 1 つも選ばれていないため、共通設定の投稿タイプを使います。</p></div>';
        }
    }

    /**
     * メタボックスの追加
     */
        public function add_metabox() {
        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        $metabox_post_types = isset($options['metabox_post_types']) ? $options['metabox_post_types'] : array('post');

        foreach ($metabox_post_types as $post_type) {
            add_meta_box(
                'kashiwazaki_seo_related_posts',
                '🔗 Kashiwazaki SEO Related Posts',
                array($this, 'render_metabox'),
                $post_type,
                'normal',
                'high'
            );
        }
    }

    /**
     * メタボックスの「この記事だけの値」と「設定画面の値」の説明の行
     */
    private function default_note($key, $text) {
        return '<p class="description ksrp-default-note"><span class="ksrp-badge" data-ksrp-badge="' . esc_attr($key) . '" hidden>この記事だけの値</span> 設定画面の値: <strong>' . esc_html($text) . '</strong></p>';
    }

    private function category_names($ids) {
        $names = array();
        foreach ((array) $ids as $id) {
            $category = get_category($id);
            if ($category && !is_wp_error($category)) {
                $names[] = $category->name;
            }
        }
        return $names ? implode('、', $names) : 'すべてのカテゴリ';
    }

    /**
     * メタボックスのレンダリング
     */
    public function render_metabox($post) {
        wp_nonce_field('kashiwazaki_seo_related_posts_nonce', 'kashiwazaki_seo_related_posts_nonce');

        $post_type_obj = get_post_type_object($post->post_type);
        $defaults = kashiwazaki_seo_related_posts_get_type_defaults($post->post_type);
        $settings = kashiwazaki_seo_related_posts_get_post_settings($post->ID);
        $enabled = get_post_meta($post->ID, '_kashiwazaki_seo_related_posts_enabled', true) === '1';
        $all_post_types = get_post_types(array('public' => true), 'objects');
        $prefix = 'kashiwazaki_seo_related_posts_';

        $default_type_labels = array();
        foreach ($all_post_types as $type) {
            if (in_array($type->name, $defaults['target_post_types'], true)) {
                $default_type_labels[] = $type->label;
            }
        }
        $summary = array(
            'max_posts' => '表示する数',
            'display_method' => '表示形式',
            'insert_position' => '出す場所',
            'target_post_types' => '選ぶ投稿タイプ',
            'filter_categories' => '選ぶカテゴリ',
            'color_theme' => '色',
            'heading_text' => '見出し',
            'heading_tag' => '見出しタグ',
        );
        ?>

        <div id="kashiwazaki-related-posts-settings">

            <div class="ksrp-main-switch">
                <label>
                    <input type="checkbox" id="<?php echo $prefix; ?>enabled" name="<?php echo $prefix; ?>enabled" value="1" <?php checked($enabled); ?> />
                    <strong>この記事で関連記事を表示する</strong>
                </label><?php echo $this->help_tip("ON にして記事を保存すると、この記事の本文に関連記事を自動で入れます。\n投稿タイプの全記事をまとめて ON にするには、投稿タイプ別設定の「すべて有効化」を使います。\n新しい記事を最初から ON にするかも、投稿タイプ別設定で選べます。"); ?>
                <p class="description" id="ksrp-off-note"<?php echo $enabled ? ' hidden' : ''; ?>>今は OFF です。この記事には、関連記事が自動では出ません。</p>
            </div>

            <div id="kashiwazaki-related-posts-detailed-settings"<?php echo $enabled ? '' : ' style="display: none;"'; ?>>

                <div class="ksrp-box">
                    <h4>現在の設定状況<?php echo $this->help_tip("この記事で使う値です。下の詳細設定を変えると、すぐに書き換わります（記事を保存すると確定します）。\n「この記事だけの値」が付いていない項目は、設定画面の値を変えると一緒に変わります。"); ?></h4>
                    <ul class="ksrp-summary">
                        <?php foreach ($summary as $key => $label): ?>
                            <li><strong><?php echo esc_html($label); ?>:</strong> <span data-ksrp-value="<?php echo esc_attr($key); ?>"></span> <span class="ksrp-badge" data-ksrp-badge="<?php echo esc_attr($key); ?>" hidden>この記事だけの値</span></li>
                        <?php endforeach; ?>
                    </ul>
                    <button type="button" id="toggle-detailed-settings" class="button button-secondary" aria-expanded="false" aria-controls="detailed-settings-content">詳細設定を開く</button>
                </div>

                <div id="detailed-settings-content" class="ksrp-box" style="display: none;">
                <div class="ksrp-box-head">
                    <h4>詳細設定</h4>
                    <div>
                        <button type="button" id="kashiwazaki-reset-to-defaults" class="button button-small">この記事を設定画面の値に戻す</button><?php echo $this->help_tip("下の欄を、投稿タイプ別のカスタム設定（なければ共通設定）の値に戻します。記事を保存すると確定します。", 'right'); ?>
                        <?php if (current_user_can('manage_options')): ?>
                        <button type="button" id="kashiwazaki-reset-all-posts" class="button button-small ksrp-button-danger">「<?php echo esc_html($post_type_obj->label); ?>」の全記事を設定画面の値に戻す</button><?php echo $this->help_tip("この投稿タイプの全記事で、記事ごとに決めた設定を消し、カスタム設定（なければ共通設定）に合わせます。表示の ON/OFF はそのままです。\n投稿タイプ別設定の「すべて現在の設定値を反映」と同じ操作です。元に戻せません。", 'right'); ?>
                        <?php endif; ?>
                    </div>
                </div>
                <p class="description">ここで変えた項目は、この記事だけに使います。変えていない項目は、設定画面の値にいつも合わせます。</p>

                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="<?php echo $prefix; ?>max_posts">表示する数</label><?php echo $this->help_tip("この記事に表示する関連記事の数です（1〜20）。記事を保存すると確定します。"); ?></th>
                        <td>
                            <input type="number" id="<?php echo $prefix; ?>max_posts" name="<?php echo $prefix; ?>max_posts" value="<?php echo esc_attr($settings['max_posts']); ?>" min="1" max="20" style="width: 80px;" /> 件（1〜20）
                            <?php echo $this->default_note('max_posts', $defaults['max_posts'] . ' 件'); ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">表示形式<?php echo $this->help_tip("リスト: 記事名だけを縦に並べます。\nグリッド: 画像・記事名・抜粋を並べます。\nスライダー: 画像・記事名・抜粋を横に送ります。"); ?></th>
                        <td>
                            <fieldset>
                                <legend class="screen-reader-text"><span>表示形式</span></legend>
                                <?php foreach ($this->get_choices('display_method') as $value => $label): ?>
                                <label><input type="radio" name="<?php echo $prefix; ?>display_method" value="<?php echo esc_attr($value); ?>" <?php checked($settings['display_method'], $value); ?> /> <?php echo esc_html($label); ?></label><br/>
                                <?php endforeach; ?>
                            </fieldset>
                            <?php echo $this->default_note('display_method', $this->choice_label('display_method', $defaults['display_method'])); ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo $prefix; ?>insert_position">出す場所</label><?php echo $this->help_tip("関連記事を本文のどこに自動で入れるかです。"); ?></th>
                        <td>
                            <select id="<?php echo $prefix; ?>insert_position" name="<?php echo $prefix; ?>insert_position">
                                <?php foreach ($this->get_choices('insert_position') as $value => $label): ?>
                                <option value="<?php echo esc_attr($value); ?>" <?php selected($settings['insert_position'], $value); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php echo $this->default_note('insert_position', $this->choice_label('insert_position', $defaults['insert_position'])); ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">選ぶ投稿タイプ<?php echo $this->help_tip("チェックした投稿タイプの記事だけが、この記事の関連記事の候補になります。\n1 つもチェックがないときは、設定画面の値を使います。"); ?></th>
                        <td>
                            <div class="ksrp-check-buttons">
                                <button type="button" class="button button-small" data-ksrp-check="target_post_types" data-checked="1">全チェック</button>
                                <button type="button" class="button button-small" data-ksrp-check="target_post_types" data-checked="0">全解除</button>
                            </div>
                            <fieldset>
                                <legend class="screen-reader-text"><span>選ぶ投稿タイプ</span></legend>
                                <div class="ksrp-scroll">
                                <?php foreach (array_diff_key($all_post_types, array('attachment' => 1)) as $type): ?>
                                    <label>
                                        <input type="checkbox" name="<?php echo $prefix; ?>target_post_types[]" value="<?php echo esc_attr($type->name); ?>" data-label="<?php echo esc_attr($type->label); ?>" <?php checked(in_array($type->name, $settings['target_post_types'], true)); ?> />
                                        <?php echo esc_html($type->label); ?> <small>(<?php echo esc_html($type->name); ?>)</small>
                                    </label>
                                <?php endforeach; ?>
                                </div>
                            </fieldset>
                            <?php echo $this->default_note('target_post_types', implode('、', $default_type_labels)); ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">選ぶカテゴリ<?php echo $this->help_tip("チェックしたカテゴリの記事だけが、この記事の関連記事の候補になります。\nチェックなしなら、すべてのカテゴリが対象です。"); ?></th>
                        <td>
                            <div class="ksrp-check-buttons">
                                <button type="button" class="button button-small" data-ksrp-check="filter_categories" data-checked="1">全チェック</button>
                                <button type="button" class="button button-small" data-ksrp-check="filter_categories" data-checked="0">全解除</button>
                            </div>
                            <fieldset>
                                <legend class="screen-reader-text"><span>選ぶカテゴリ</span></legend>
                                <div class="ksrp-scroll">
                                <?php foreach (get_categories(array('orderby' => 'name', 'order' => 'ASC', 'hide_empty' => false)) as $category): ?>
                                    <label>
                                        <input type="checkbox" name="<?php echo $prefix; ?>filter_categories[]" value="<?php echo esc_attr($category->term_id); ?>" data-label="<?php echo esc_attr($category->name); ?>" <?php checked(in_array((int) $category->term_id, array_map('intval', $settings['filter_categories']), true)); ?> />
                                        <?php echo esc_html($category->name); ?> <small>(<?php echo esc_html(number_format($category->count)); ?> 記事)</small>
                                    </label>
                                <?php endforeach; ?>
                                </div>
                            </fieldset>
                            <p class="description">チェックなしなら、すべてのカテゴリから選びます。</p>
                            <?php echo $this->default_note('filter_categories', $this->category_names($defaults['filter_categories'])); ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">色<?php echo $this->help_tip("この記事の関連記事欄の色です。"); ?></th>
                        <td>
                            <?php $this->render_color_radios($prefix . 'color_theme', $settings['color_theme']); ?>
                            <?php echo $this->default_note('color_theme', $this->choice_label('color_theme', $defaults['color_theme'])); ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo $prefix; ?>heading_text">見出し</label><?php echo $this->help_tip("この記事の関連記事欄の見出しの文字です。空欄にすると、設定画面の値を使います。"); ?></th>
                        <td>
                            <input type="text" id="<?php echo $prefix; ?>heading_text" name="<?php echo $prefix; ?>heading_text" value="<?php echo esc_attr($settings['heading_text']); ?>" class="regular-text" />
                            <?php echo $this->default_note('heading_text', $defaults['heading_text'] !== '' ? $defaults['heading_text'] : '（見出しなし）'); ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="<?php echo $prefix; ?>heading_tag">見出しタグ</label><?php echo $this->help_tip("見出しに使う HTML タグです。本文の見出しの段階に合わせて選びます。"); ?></th>
                        <td>
                            <select id="<?php echo $prefix; ?>heading_tag" name="<?php echo $prefix; ?>heading_tag">
                                <?php foreach (array('h2', 'h3', 'h4', 'div') as $tag): ?>
                                <option value="<?php echo esc_attr($tag); ?>" <?php selected($settings['heading_tag'], $tag); ?>><?php echo esc_html(strtoupper($tag)); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php echo $this->default_note('heading_tag', strtoupper(kashiwazaki_seo_related_posts_sanitize_heading_tag($defaults['heading_tag']))); ?>
                        </td>
                    </tr>
                </table>
                </div>

                <div class="ksrp-box">
                    <h4>選ばれる関連記事を確かめる<?php echo $this->help_tip("「関連記事を取得」を押すと、上の設定で選ばれる関連記事をその場で作って表示します。\n押さなくても、記事が表示されたときに自動で選ばれます。"); ?></h4>
                    <?php
                    $cached_results = get_post_meta($post->ID, KashiwazakiSEORelatedPosts_RelatedPosts::CACHE_RESULTS, true);
                    $cached_timestamp = (int) get_post_meta($post->ID, KashiwazakiSEORelatedPosts_RelatedPosts::CACHE_TIMESTAMP, true);
                    $lifetime = max(1, absint(kashiwazaki_seo_related_posts_get_type_setting($post->ID, 'cache_lifetime', 24)));
                    $has_cache = is_array($cached_results) && !empty($cached_results) && $cached_timestamp;
                    $expired = $has_cache && time() - $cached_timestamp >= $lifetime * HOUR_IN_SECONDS;
                    ?>
                    <p>
                        <button type="button" id="kashiwazaki-fetch-related-posts" class="button button-primary">関連記事を取得</button>
                        <span id="ksrp-clear-wrap"<?php echo $has_cache ? '' : ' hidden'; ?>><button type="button" id="kashiwazaki-clear-cache" class="button button-secondary">キャッシュクリア</button><?php echo $this->help_tip("この記事に保存してある関連記事を消します。次に記事が表示されたときに、保存済みの設定で選び直します。"); ?></span>
                        <span id="kashiwazaki-fetch-status" role="status"></span>
                    </p>
                    <p id="ksrp-cache-info" class="description"><?php
                        if ($has_cache) {
                            echo esc_html($this->cache_info_text($cached_timestamp, (string) get_post_meta($post->ID, KashiwazakiSEORelatedPosts_RelatedPosts::CACHE_MODEL, true), $lifetime));
                            echo $expired ? '。<strong>期限が切れています。</strong>次に記事が表示されたときに選び直します。' : '';
                        }
                    ?></p>
                    <div id="kashiwazaki-related-posts-list">
                        <?php echo $has_cache && !$expired ? $this->generate_related_posts_html($cached_results) : '<p>「関連記事を取得」を押すと、選ばれる記事がここに出ます。</p>'; ?>
                    </div>
                </div>
            </div>
        </div>

        <script>
        jQuery(function ($) {
            var prefix = <?php echo wp_json_encode($prefix); ?>;
            var defaults = <?php echo wp_json_encode($defaults); ?>;
            var lists = { target_post_types: true, filter_categories: true };
            var emptyText = { filter_categories: 'すべてのカテゴリ', target_post_types: '設定画面の値', heading_text: '設定画面の値' };
            var $root = $('#kashiwazaki-related-posts-settings');
            var message = function (text, type) {
                var $notice = $('<div class="notice inline" role="status"><p></p></div>').addClass('notice-' + (type || 'success'));
                $notice.find('p').text(text);
                $root.children('.notice').remove();
                $root.prepend($notice);
            };

            function read(key) {
                if (lists[key]) {
                    return $root.find('[name="' + prefix + key + '[]"]:checked').map(function () { return String(this.value); }).get().sort();
                }
                var $field = $root.find('[name="' + prefix + key + '"]');
                return String($field.is(':radio') ? ($field.filter(':checked').val() || '') : $field.val()).trim();
            }
            function label(key) {
                if (lists[key]) {
                    return $root.find('[name="' + prefix + key + '[]"]:checked').map(function () { return $(this).data('label'); }).get().join('、');
                }
                var $field = $root.find('[name="' + prefix + key + '"]');
                if ($field.is('select')) { return $field.find('option:selected').text(); }
                if ($field.is(':radio')) { return $.trim($field.filter(':checked').parent().text()); }
                return $field.val() + (key === 'max_posts' ? ' 件' : '');
            }
            function refresh() {
                $root.find('[data-ksrp-value]').each(function () {
                    var key = $(this).data('ksrp-value');
                    var value = read(key);
                    var isDefault = lists[key]
                        ? JSON.stringify(value) === JSON.stringify((defaults[key] || []).map(String).sort()) || (key === 'target_post_types' && !value.length)
                        : value === String(defaults[key]) || value === '';
                    $(this).text(value.length ? label(key) : (emptyText[key] || '設定画面の値'));
                    $root.find('[data-ksrp-badge="' + key + '"]').prop('hidden', isDefault);
                });
            }
            $root.on('change input', ':input', refresh);
            refresh();

            $('#' + prefix + 'enabled').on('change', function () {
                $('#kashiwazaki-related-posts-detailed-settings').toggle(this.checked);
                $('#ksrp-off-note').prop('hidden', this.checked);
            });

            $('#toggle-detailed-settings').on('click', function () {
                var open = $('#detailed-settings-content').is(':visible');
                $('#detailed-settings-content').toggle(!open);
                $(this).text(open ? '詳細設定を開く' : '詳細設定を閉じる').attr('aria-expanded', String(!open));
            });

            $root.on('click', '[data-ksrp-check]', function () {
                $root.find('[name="' + prefix + $(this).data('ksrp-check') + '[]"]').prop('checked', String($(this).data('checked')) === '1');
                refresh();
            });

            $('#kashiwazaki-reset-to-defaults').on('click', function () {
                $.each(defaults, function (key, value) {
                    if (lists[key]) {
                        var values = value.map(String);
                        $root.find('[name="' + prefix + key + '[]"]').each(function () { this.checked = values.indexOf(this.value) !== -1; });
                        return;
                    }
                    var $field = $root.find('[name="' + prefix + key + '"]');
                    if ($field.is(':radio')) {
                        $field.each(function () { this.checked = this.value === String(value); });
                    } else {
                        $field.val(value);
                    }
                });
                refresh();
                message('設定画面の値に戻しました。記事を保存すると確定します。');
            });

            $('#kashiwazaki-reset-all-posts').on('click', function () {
                var name = <?php echo wp_json_encode($post_type_obj->label); ?>;
                if (!confirm('「' + name + '」のすべての記事で、記事ごとに決めた件数・色・見出しなどの設定を消し、設定画面の値に合わせますか？\n\n表示の ON/OFF はそのままです。元に戻せません。')) {
                    return;
                }
                var $button = $(this);
                var text = $button.text();
                $button.prop('disabled', true).text('処理中...');
                $.post(kashiwazaki_related_posts_ajax.ajax_url, {
                    action: 'kashiwazaki_reset_all_posts_to_defaults',
                    post_type: <?php echo wp_json_encode($post->post_type); ?>,
                    nonce: kashiwazaki_related_posts_ajax.nonce
                }).done(function (response) {
                    if (response && response.success) {
                        $('#kashiwazaki-reset-to-defaults').trigger('click');
                        message(response.data.message);
                    } else {
                        message('エラー: ' + (response && response.data ? response.data : '不明なエラー'), 'error');
                    }
                }).fail(function () {
                    message('通信エラーが発生しました。もう一度押してください。', 'error');
                }).always(function () {
                    $button.prop('disabled', false).text(text);
                });
            });

            $('#kashiwazaki-fetch-related-posts').on('click', function () {
                var $button = $(this);
                var $status = $('#kashiwazaki-fetch-status');
                var $list = $('#kashiwazaki-related-posts-list');
                var text = $button.text();
                var show = function (value) { $list.empty().append($('<p>').text(value)); };

                $button.prop('disabled', true).text('取得中...');
                $status.html('<span class="spinner is-active" style="float: none; margin: 0 4px 0 0;"></span>');
                $status.append(document.createTextNode('関連記事を選んでいます...'));
                var timer = setTimeout(function () {
                    $status.contents().last().replaceWith(document.createTextNode('時間がかかっています。GPT を使う選び方では、1 分ほどかかることがあります。'));
                }, 8000);

                $.ajax({
                    url: kashiwazaki_related_posts_ajax.ajax_url,
                    type: 'POST',
                    timeout: 130000,
                    data: {
                        action: 'kashiwazaki_fetch_related_posts',
                        post_id: $('#post_ID').val(),
                        max_posts: read('max_posts'),
                        target_post_types: read('target_post_types'),
                        filter_categories: read('filter_categories').concat('0'),
                        nonce: kashiwazaki_related_posts_ajax.nonce
                    }
                }).done(function (response) {
                    if (!response || !response.success) {
                        $status.text('エラー: ' + (response && response.data ? response.data : '不明なエラー'));
                        show('関連記事を取得できませんでした。');
                        return;
                    }
                    var data = response.data;
                    $status.text((data.degraded ? '仮の結果です（' : '取得しました（') + data.count + ' 件）' + (data.note ? '。' + data.note : ''));
                    $list.html(data.html);
                    $('#ksrp-cache-info').text(data.info);
                    $('#ksrp-clear-wrap').prop('hidden', data.degraded);
                }).fail(function (xhr, status) {
                    $status.text(status === 'timeout' ? '時間切れです' : '通信エラーです');
                    show('少し待ってから、もう一度「関連記事を取得」を押してください。');
                }).always(function () {
                    clearTimeout(timer);
                    $button.prop('disabled', false).text(text);
                });
            });

            $('#kashiwazaki-clear-cache').on('click', function () {
                var $button = $(this);
                var $status = $('#kashiwazaki-fetch-status');
                $button.prop('disabled', true);
                $.post(kashiwazaki_related_posts_ajax.ajax_url, {
                    action: 'kashiwazaki_clear_cache',
                    post_id: $('#post_ID').val(),
                    nonce: kashiwazaki_related_posts_ajax.nonce
                }).done(function (response) {
                    if (response && response.success) {
                        $status.text('キャッシュを消しました。次に記事が表示されたときに選び直します。');
                        $('#kashiwazaki-related-posts-list').html('<p>「関連記事を取得」を押すと、選ばれる記事がここに出ます。</p>');
                        $('#ksrp-cache-info').empty();
                        $('#ksrp-clear-wrap').prop('hidden', true);
                    } else {
                        $status.text('エラー: ' + (response && response.data ? response.data : 'キャッシュを消せませんでした'));
                    }
                }).fail(function () {
                    $status.text('通信エラーが発生しました。もう一度押してください。');
                }).always(function () {
                    $button.prop('disabled', false);
                });
            });
        });
        </script>
        <?php
    }

    private function cache_info_text($timestamp, $model, $lifetime) {
        return '最終取得: ' . $this->site_date('Y-m-d H:i', $timestamp) . ($model !== '' ? ' ／ 選び方: ' . $model : '') . ' ／ 有効期限: ' . $lifetime . ' 時間';
    }

    /**
     * 新しく作った記事を、最初から「表示する」にする（投稿タイプ別設定で選んだ投稿タイプだけ）
     */
    public function enable_new_post($post_id, $post, $update) {
        if ($update || wp_is_post_revision($post_id)) {
            return;
        }
        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        if (!empty($options['auto_enable_post_types']) && in_array($post->post_type, (array) $options['auto_enable_post_types'], true)) {
            add_post_meta($post_id, '_kashiwazaki_seo_related_posts_enabled', '1', true);
        }
    }

    /**
     * メタボックスの保存。設定画面の値と違う項目だけを記事に残す（同じ項目は、設定画面の値にいつも合わせる）
     */
    public function save_metabox($post_id) {
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($post_id)) {
            return;
        }
        if (!isset($_POST['kashiwazaki_seo_related_posts_nonce']) || !is_string($_POST['kashiwazaki_seo_related_posts_nonce']) ||
            !wp_verify_nonce(wp_unslash($_POST['kashiwazaki_seo_related_posts_nonce']), 'kashiwazaki_seo_related_posts_nonce')) {
            return;
        }
        // 1 回の保存の中で別の記事も保存されることがある。画面で編集していた記事だけに書く
        if (!isset($_POST['post_ID']) || absint($_POST['post_ID']) !== (int) $post_id || !current_user_can('edit_post', $post_id)) {
            return;
        }

        $prefix = '_kashiwazaki_seo_related_posts_';
        $posted = array();
        foreach (wp_unslash($_POST) as $key => $value) {
            if (strpos($key, 'kashiwazaki_seo_related_posts_') === 0) {
                $posted[substr($key, strlen('kashiwazaki_seo_related_posts_'))] = $value;
            }
        }

        update_post_meta($post_id, $prefix . 'enabled', empty($posted['enabled']) ? '0' : '1');

        $defaults = kashiwazaki_seo_related_posts_get_type_defaults((string) get_post_type($post_id));
        $values = array();
        if (isset($posted['max_posts']) && is_string($posted['max_posts']) && $posted['max_posts'] !== '') {
            $values['max_posts'] = max(1, min(20, absint($posted['max_posts'])));
        }
        foreach (array('display_method', 'insert_position', 'color_theme') as $key) {
            if (isset($posted[$key]) && is_string($posted[$key]) && array_key_exists($posted[$key], $this->get_choices($key))) {
                $values[$key] = $posted[$key];
            }
        }
        if (isset($posted['heading_text']) && is_string($posted['heading_text']) && trim($posted['heading_text']) !== '') {
            $values['heading_text'] = kashiwazaki_seo_related_posts_sanitize_heading_text($posted['heading_text']);
        }
        if (isset($posted['heading_tag'])) {
            $values['heading_tag'] = kashiwazaki_seo_related_posts_sanitize_heading_tag($posted['heading_tag']);
        }
        $types = $this->clean_post_types(isset($posted['target_post_types']) ? $posted['target_post_types'] : array());
        if ($types) {
            $values['target_post_types'] = $types;
        }
        $values['filter_categories'] = isset($posted['filter_categories']) && is_array($posted['filter_categories']) ? array_values(array_filter(array_map('absint', $posted['filter_categories']))) : array();

        foreach ($defaults as $key => $default) {
            $value = array_key_exists($key, $values) ? $values[$key] : $default;
            if ($this->same_setting($value, $default)) {
                delete_post_meta($post_id, $prefix . $key);
            } else {
                update_post_meta($post_id, $prefix . $key, wp_slash($key === 'filter_categories' && empty($value) ? 'all' : $value));
            }
        }

        // 内容が変わった可能性があるため、保存してある関連記事を消す
        KashiwazakiSEORelatedPosts_RelatedPosts::clear_cache($post_id);
    }

    private function same_setting($a, $b) {
        if (is_array($a)) {
            $a = array_map('strval', $a);
            $b = array_map('strval', (array) $b);
            sort($a);
            sort($b);
            return $a === $b;
        }
        return (string) $a === (string) $b;
    }

    /**
     * AJAX: 関連記事取得処理
     */
    public function ajax_fetch_related_posts() {
        if (!check_ajax_referer('kashiwazaki_fetch_related_posts', 'nonce', false)) {
            wp_send_json_error('画面を開いてから時間がたっています。ページを再読み込みしてください');
        }
        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        if (!$post_id || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error('この記事を編集する権限がありません');
        }

        // GPT の応答を待つ間に打ち切られないようにする
        set_time_limit(120);

        // 画面に入っている値で選ぶ（保存前の値も試せる）。公開の投稿タイプだけに限る
        $options = $this->related_posts->get_auto_options($post_id);
        if (!empty($_POST['max_posts'])) {
            $options['max_posts'] = max(1, min(20, absint($_POST['max_posts'])));
        }
        $types = $this->clean_post_types(isset($_POST['target_post_types']) ? wp_unslash($_POST['target_post_types']) : array());
        if ($types) {
            $options['post_types'] = $types;
        }
        if (isset($_POST['filter_categories']) && is_array($_POST['filter_categories'])) {
            $options['filter_categories'] = array_values(array_filter(array_map('absint', $_POST['filter_categories'])));
        }
        // GPT（有料）をこの操作で呼んでよいのは管理者だけ（それ以外の利用者には仮の結果を出し、GPT の選定はバックグラウンドに回す）
        $options['allow_paid_api'] = current_user_can('manage_options');

        $related_posts = $this->related_posts->get_related_posts($post_id, $options);
        $degraded = $this->related_posts->is_last_result_degraded();
        $unsaved = !$this->related_posts->is_auto_options($post_id, $options);
        if (!$degraded && !empty($related_posts)) {
            $this->related_posts->store_cache($post_id, $related_posts, $options);
        }

        $note = '';
        if ($degraded) {
            $note = '記事のベクトルか GPT の選定がまだ終わっていないため、文字の一致などで選んでいます。少し待ってから、もう一度押してください';
        } elseif ($unsaved) {
            $note = '保存前の設定で選んだ結果です。記事を保存すると確定します';
        }
        $model = !empty($options['use_ai']) ? $this->related_posts->get_used_model_label() : '文字の一致（AI なし）';
        $lifetime = max(1, absint(kashiwazaki_seo_related_posts_get_type_setting($post_id, 'cache_lifetime', 24)));
        wp_send_json_success(array(
            'html' => $this->generate_related_posts_html($related_posts),
            'count' => count($related_posts),
            'degraded' => $degraded,
            'note' => $note,
            'info' => $degraded ? '' : $this->cache_info_text(time(), $model, $lifetime),
        ));
    }

    /**
     * 関連記事リストのHTML生成
     */
    private function generate_related_posts_html($items) {
        $html = '';
        foreach ($items as $item) {
            $id = isset($item['post_id']) ? $item['post_id'] : (isset($item['id']) ? $item['id'] : 0);
            $post = $id ? get_post($id) : null;
            if (!kashiwazaki_seo_related_posts_is_listable($post)) {
                continue;
            }
            $type = get_post_type_object($post->post_type);
            $html .= '<li><a href="' . esc_url(get_permalink($post)) . '" target="_blank" rel="noopener">' . esc_html($post->post_title !== '' ? $post->post_title : '(タイトルなし)') . '</a>';
            $html .= '<br><small>' . esc_html($type ? $type->label : $post->post_type) . ' ／ ' . esc_html(mysql2date('Y-m-d', $post->post_date));
            $html .= isset($item['score']) && is_numeric($item['score']) ? ' ／ 近さの点数 ' . esc_html(round($item['score'], 1)) : '';
            $html .= !empty($item['reason']) ? '<br>理由: ' . esc_html($item['reason']) : '';
            $html .= '</small></li>';
        }
        return $html !== '' ? '<ol>' . $html . '</ol>' : '<p>関連記事が見つかりませんでした。「選ぶ投稿タイプ」と「選ぶカテゴリ」で、候補を絞りすぎていないかを確かめてください。</p>';
    }

    /**
     * AJAX: キャッシュクリア処理
     */
    public function ajax_clear_cache() {
        if (!check_ajax_referer('kashiwazaki_fetch_related_posts', 'nonce', false)) {
            wp_send_json_error('画面を開いてから時間がたっています。ページを再読み込みしてください');
        }
        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        if (!$post_id || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error('この記事を編集する権限がありません');
        }
        KashiwazakiSEORelatedPosts_RelatedPosts::clear_cache($post_id);
        wp_send_json_success();
    }

    /**
     * 投稿タイプをまとめて操作する AJAX の、共通の確認。投稿タイプのオブジェクトを返す
     */
    private function check_bulk_request($nonce_action) {
        if (!check_ajax_referer($nonce_action, 'nonce', false)) {
            wp_send_json_error('画面を開いてから時間がたっています。ページを再読み込みしてください');
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error('この操作は管理者だけができます');
        }
        $post_type = isset($_POST['post_type']) && is_string($_POST['post_type']) ? get_post_type_object(sanitize_key(wp_unslash($_POST['post_type']))) : null;
        if (!$post_type || !$post_type->public) {
            wp_send_json_error('無効な投稿タイプです');
        }
        return $post_type;
    }

    private function get_all_post_ids($post_type) {
        return get_posts(array(
            'post_type' => $post_type,
            'post_status' => 'any',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'suppress_filters' => true,
        ));
    }

    /**
     * AJAX: 同じ投稿タイプのすべての記事で、記事ごとの設定を消す（表示の ON/OFF は残す）
     */
    public function ajax_reset_all_posts_to_defaults() {
        $post_type = $this->check_bulk_request('kashiwazaki_fetch_related_posts');
        $post_ids = $this->get_all_post_ids($post_type->name);
        foreach ($post_ids as $post_id) {
            foreach (array_keys(kashiwazaki_seo_related_posts_base_settings()) as $key) {
                delete_post_meta($post_id, '_kashiwazaki_seo_related_posts_' . $key);
            }
            KashiwazakiSEORelatedPosts_RelatedPosts::clear_cache($post_id);
        }
        wp_send_json_success(array(
            'message' => sprintf('「%s」の %d 件の記事で記事ごとの設定を消し、現在の設定値に合わせました。', $post_type->label, count($post_ids)),
            'count' => count($post_ids)
        ));
    }

    /**
     * AJAX: 投稿タイプのすべての記事で、関連記事の表示を ON・OFF にする
     */
    public function ajax_enable_all_posts() {
        $post_type = $this->check_bulk_request('kashiwazaki_admin_action');
        $enabled = !isset($_POST['enabled']) || $_POST['enabled'] !== '0';
        $post_ids = $this->get_all_post_ids($post_type->name);
        foreach ($post_ids as $post_id) {
            update_post_meta($post_id, '_kashiwazaki_seo_related_posts_enabled', $enabled ? '1' : '0');
        }
        wp_send_json_success(array(
            'message' => sprintf('「%s」の %d 件の記事を、関連記事を%s（%s）にしました。', $post_type->label, count($post_ids), $enabled ? '表示する' : '表示しない', $enabled ? 'ON' : 'OFF'),
            'count' => count($post_ids)
        ));
    }
}
