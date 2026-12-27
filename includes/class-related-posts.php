<?php

if (!defined('ABSPATH')) exit;

class KashiwazakiSEORelatedPosts_RelatedPosts {

    private $similarity_calculator;
    private $api;
    private $embeddings;
    // 直近の結果が本来の方法で作れなかったか（API 失敗・ベクトル未作成の記事あり）。true ならキャッシュしない
    private $last_result_degraded = false;

    // キャッシュの保存先（投稿メタ）
    const CACHE_RESULTS = '_kashiwazaki_seo_related_posts_cached_results';
    const CACHE_TIMESTAMP = '_kashiwazaki_seo_related_posts_cached_timestamp';
    const CACHE_SIGNATURE = '_kashiwazaki_seo_related_posts_cached_signature';
    const CACHE_MODEL = '_kashiwazaki_seo_related_posts_used_model';
    const CACHE_VARIANTS = '_kashiwazaki_seo_related_posts_cached_variants';
    // 1 記事に残す、自動挿入と違う条件のキャッシュの数
    const MAX_VARIANTS = 5;

    // GPT の選定をバックグラウンドで行う単発の予約（WP-Cron）
    const GPT_HOOK = 'kashiwazaki_seo_related_posts_gpt_select';
    // 記事ごとに GPT を呼んでから次に呼ぶまで空ける時間の印（transient の接頭辞）
    const GPT_WAIT_PREFIX = 'kashiwazaki_seo_related_posts_gpt_wait_';
    // GPT がエラーを返したときにサイト全体で GPT を止める印
    const GPT_BACKOFF = 'kashiwazaki_seo_related_posts_gpt_backoff';

    public function __construct($similarity_calculator, $api, $embeddings = null) {
        $this->similarity_calculator = $similarity_calculator;
        $this->api = $api;
        $this->embeddings = $embeddings;

        add_action(self::GPT_HOOK, array($this, 'run_gpt_refresh'), 10, 2);
    }

    /**
     * 直近の get_related_posts() の結果が暫定のもの（キャッシュすべきでない）か
     */
    public function is_last_result_degraded() {
        return $this->last_result_degraded;
    }

    /**
     * 関連記事の選び方: embedding / embedding_gpt / gpt
     */
    public function get_selection_mode() {
        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        $mode = isset($options['selection_mode']) ? $options['selection_mode'] : 'embedding';
        return in_array($mode, array('embedding', 'embedding_gpt', 'gpt'), true) ? $mode : 'embedding';
    }

    /**
     * 結果に記録する「使ったモデル」
     */
    public function get_used_model_label() {
        $options = get_option('kashiwazaki_seo_related_posts_options', array());
        $chat_model = isset($options['openai_model']) && is_string($options['openai_model']) ? $options['openai_model'] : 'gpt-4o-mini';
        $mode = $this->get_selection_mode();
        if ($mode === 'gpt') {
            return $chat_model;
        }
        $embedding_model = $this->embeddings ? $this->embeddings->get_model() : '';
        return $mode === 'embedding_gpt' ? $embedding_model . ' + ' . $chat_model : $embedding_model;
    }

    public function get_related_posts($post_id, $options = array()) {
        $defaults = array(
            'max_posts' => 5,
            'use_ai' => false,
            'method' => 'similarity',
            'exclude_current' => true,
            'post_types' => array('post'),
            'min_score' => 25
        );

        $options = wp_parse_args($options, $defaults);

        // post_typesが文字列の場合は配列に変換
        if (isset($options['post_types']) && is_string($options['post_types'])) {
            $options['post_types'] = array_map('trim', explode(',', $options['post_types']));
        }



        $current_post = get_post($post_id);
        if (!$current_post) {
            return array();
        }

        $this->last_result_degraded = false;
        $is_ai_enabled = $this->is_ai_enabled();

        if ($options['use_ai'] && $is_ai_enabled) {
            $mode = $this->get_selection_mode();
            // GPT（有料）を呼んでよいのは、呼び出し元が allow_paid_api=true を渡したとき（管理者の操作・バックグラウンドの予約処理）だけ。
            // 公開ページの表示（ショートコード・ウィジェット）では呼ばない
            $needs_gpt = ($mode === 'gpt' || $mode === 'embedding_gpt' || !$this->embeddings);
            $gpt_allowed = $needs_gpt && $this->may_call_gpt($options);

            if ($mode !== 'gpt' && $this->embeddings) {
                $result = $this->get_related_posts_with_embeddings($post_id, $options, $mode === 'embedding_gpt' && $gpt_allowed);
            } elseif ($gpt_allowed) {
                $result = $this->get_related_posts_with_ai($post_id, $options);
            } else {
                $result = $this->get_related_posts_by_similarity($post_id, $options);
            }

            if ($needs_gpt && !$gpt_allowed) {
                // GPT で選ぶ設定なのに今は呼べない: 暫定の結果としてキャッシュせず、GPT の選定をバックグラウンドに予約する
                $this->last_result_degraded = true;
                $this->schedule_gpt_refresh($post_id, $options);
            }
        } else {
            $result = $this->get_related_posts_by_similarity($post_id, $options);
        }
        return $result;
    }

    private function get_related_posts_by_similarity($post_id, $options) {
        $candidate_posts = $this->get_candidate_posts($post_id, $options);
        $all_scored_posts = array(); // すべての候補のスコア
        $added_post_ids = array(); // 追加済みのpost_idを追跡
        $debug_info = array(); // デバッグ情報を保存

        $debug_mode = get_option('kashiwazaki_seo_related_posts_debug_mode', false);

        // すべての候補記事のスコアを計算
        foreach ($candidate_posts as $candidate_id) {
            if ($options['exclude_current'] && $candidate_id == $post_id) {
                continue;
            }

            // 重複チェック：既に追加済みの記事はスキップ
            if (in_array($candidate_id, $added_post_ids)) {
                continue;
            }

            $score = $this->similarity_calculator->calculate_similarity($post_id, $candidate_id, null, $debug_mode, $options);

            // すべての記事を配列に保存（min_scoreでフィルタリングしない）
            $all_scored_posts[] = array(
                'post_id' => $candidate_id,
                'score' => $score,
                'post' => get_post($candidate_id)
            );

            // デバッグモードの場合、詳細情報を保存
            if ($debug_mode) {
                $candidate_post = get_post($candidate_id);
                $score_details = $this->similarity_calculator->get_last_score_details();
                $debug_info[] = array(
                    'post_id' => $candidate_id,
                    'title' => $candidate_post ? $candidate_post->post_title : 'Unknown',
                    'total_score' => $score,
                    'details' => $score_details,
                    'passed' => $score >= $options['min_score']
                );
            }

            $added_post_ids[] = $candidate_id; // 追加したIDを記録
        }

        // スコア順にソート（降順）
        usort($all_scored_posts, function($a, $b) {
            $score_a = floatval($a['score']);
            $score_b = floatval($b['score']);
            if ($score_b == $score_a) return 0;
            return ($score_b > $score_a) ? 1 : -1;
        });

        // min_scoreを満たす記事を抽出
        $high_score_posts = array_filter($all_scored_posts, function($post) use ($options) {
            return $post['score'] >= $options['min_score'];
        });

        // 候補が十分にある場合は、必ず max_posts 件を返す
        if (count($high_score_posts) >= $options['max_posts']) {
            // 高スコア記事から指定数を返す
            $final_result = array_slice($high_score_posts, 0, $options['max_posts']);
        } else {
            // 高スコア記事が不足している場合は、全候補から上位を返す
            $final_result = array_slice($all_scored_posts, 0, $options['max_posts']);
        }

        // デバッグ情報を保存
        if ($debug_mode) {
            update_post_meta($post_id, '_kashiwazaki_debug_info', array(
                'candidate_count' => count($candidate_posts),
                'min_score' => $options['min_score'],
                'passed_count' => count($high_score_posts),
                'final_count' => count($final_result),
                'all_candidates' => $debug_info
            ));
        }

        return $final_result;
    }

    private function get_related_posts_with_ai($post_id, $options) {
        $candidate_posts = $this->get_candidate_posts($post_id, $options);

        if (empty($candidate_posts)) {
            return $this->get_related_posts_by_similarity($post_id, $options);
        }

                $ai_threshold = get_option('kashiwazaki_seo_related_posts_ai_threshold', 25);
        $pre_filtered_candidates = array();

        // AI分析用候補数追加設定を取得
        $ai_candidate_buffer = absint(kashiwazaki_seo_related_posts_get_type_setting($post_id, 'ai_candidate_buffer', 20));
        $ai_candidate_limit = $options['max_posts'] + $ai_candidate_buffer;

        if (count($candidate_posts) > $ai_candidate_limit) {
            $candidate_scores = array();

            foreach ($candidate_posts as $candidate_id) {
                if ($options['exclude_current'] && $candidate_id == $post_id) {
                    continue;
                }

                $score = $this->similarity_calculator->calculate_similarity($post_id, $candidate_id, null, false, $options);
                $candidate_scores[] = array(
                    'post_id' => $candidate_id,
                    'score' => $score
                );
            }

            // スコア順でソート
            usort($candidate_scores, function($a, $b) {
                $score_a = floatval($a['score']);
                $score_b = floatval($b['score']);
                if ($score_b == $score_a) return 0;
                return ($score_b > $score_a) ? 1 : -1;
            });

                        // 上位（最大表示数+設定値）件を取得
            $pre_filtered_candidates = array_slice($candidate_scores, 0, $ai_candidate_limit);
            $candidate_post_ids = array_column($pre_filtered_candidates, 'post_id');

            $last_index = count($pre_filtered_candidates) - 1;
        } else {
            $candidate_post_ids = $candidate_posts;
            $current_count = count($candidate_post_ids);

            if ($current_count < $ai_candidate_limit) {
                // 不足分をランダムに追加
                $needed_count = $ai_candidate_limit - $current_count;

                $random_posts = $this->get_random_posts($post_id, $options, $needed_count, $candidate_post_ids);
                $candidate_post_ids = array_merge($candidate_post_ids, $random_posts);

            } else {
            }
        }

        if (empty($candidate_post_ids)) {
            return $this->get_related_posts_by_similarity($post_id, $options);
        }


        $current_post = get_post($post_id);
        $current_post_data = $this->extract_post_data($current_post);
        $candidate_posts_data = array();

        foreach ($candidate_post_ids as $candidate_id) {
            $candidate_post = get_post($candidate_id);
            if ($candidate_post) {
                $candidate_posts_data[] = $this->extract_post_data($candidate_post);
            }
        }

        $api_key = kashiwazaki_seo_related_posts_get_api_key();
        $model = ''; // 実際のモデルは API クラスが設定（openai_model）から決める

        if (empty($api_key)) {
            return $this->get_related_posts_by_similarity($post_id, $options);
        }


        $search_methods = isset($options['search_methods']) ? $options['search_methods'] : null;

        $ai_result = $this->api->analyze_related_posts_with_ai(
            $current_post_data,
            $candidate_posts_data,
            $api_key,
            $model,
            $options['max_posts'],
            $search_methods
        );

        if (is_wp_error($ai_result)) {
            $this->last_result_degraded = true;
            $this->start_gpt_backoff();
            return $this->get_related_posts_by_similarity($post_id, $options);
        }


        // AIの結果から重複を完全に排除
        $ai_result_unique = array_unique($ai_result);

        $related_posts = array();
        $added_post_ids = array(); // 追加済みのpost_idを追跡

        foreach ($ai_result_unique as $index => $selected_id) {
            // 念のため、既に追加されていないか再チェック
            if (in_array($selected_id, $added_post_ids)) {
                continue;
            }

            $post = get_post($selected_id);
            if ($post) {
                // AI順位に基づいてスコアを計算（1位=100, 2位=95, 3位=90...）
                $ai_score = 100 - ($index * 5);
                $ai_score = max($ai_score, 10); // 最低10点

                $related_posts[] = array(
                    'post_id' => $selected_id,
                    'score' => $ai_score,
                    'post' => $post,
                    'method' => 'ai'
                );

                $added_post_ids[] = $selected_id;
            }
        }

        return $related_posts;
    }

    /**
     * embedding（意味の近さ）で関連記事を選ぶ。$use_gpt なら上位の候補から GPT が最終的に選ぶ
     */
    private function get_related_posts_with_embeddings($post_id, $options, $use_gpt) {
        $max_posts = max(1, (int) $options['max_posts']);
        $buffer = absint(kashiwazaki_seo_related_posts_get_type_setting($post_id, 'ai_candidate_buffer', 20));
        $want = $use_gpt ? $max_posts + $buffer : $max_posts;

        $found = $this->embeddings->find_similar_posts($post_id, $options, $want);
        if (is_wp_error($found)) {
            // 待てばベクトルができる記事だけを暫定とする
            $this->last_result_degraded = !$this->embeddings->cannot_embed($post_id);
            return $this->get_related_posts_by_similarity($post_id, $options);
        }
        if ($found['missing'] > 0) {
            // ベクトル未作成の記事がある間は暫定結果（バックグラウンドで作成を予約済み）
            $this->last_result_degraded = true;
        }

        $ranked = $found['results'];
        $method = 'embedding';

        // ベクトル未作成の記事がある間は GPT を呼ばない（結果が暫定でキャッシュされないため、呼ぶだけ無駄になる）
        if ($use_gpt && $found['missing'] === 0 && count($ranked) > $max_posts) {
            $api_key = kashiwazaki_seo_related_posts_get_api_key();
            $candidate_posts_data = array();
            foreach ($ranked as $item) {
                $candidate_post = get_post($item['post_id']);
                if ($candidate_post) {
                    $candidate_posts_data[] = $this->extract_post_data($candidate_post);
                }
            }
            $ai_result = $this->api->analyze_related_posts_with_ai(
                $this->extract_post_data(get_post($post_id)),
                $candidate_posts_data,
                $api_key,
                '',
                $max_posts,
                isset($options['search_methods']) ? $options['search_methods'] : null
            );

            if (is_wp_error($ai_result)) {
                // GPT が使えないときは意味の近さの順で出す
                $this->last_result_degraded = true;
                $this->start_gpt_backoff();
            } else {
                $scores = array();
                foreach ($ranked as $item) {
                    $scores[$item['post_id']] = $item['score'];
                }
                $reordered = array();
                foreach (array_unique(array_map('intval', $ai_result)) as $selected_id) {
                    if (isset($scores[$selected_id])) {
                        $reordered[] = array('post_id' => $selected_id, 'score' => $scores[$selected_id]);
                    }
                }
                if (!empty($reordered)) {
                    $ranked = $reordered;
                    $method = 'embedding_gpt';
                }
            }
        }

        $related_posts = array();
        $added = array();
        foreach (array_slice($ranked, 0, $max_posts) as $item) {
            $post = get_post($item['post_id']);
            if (!$post) {
                continue;
            }
            $related_posts[] = array(
                'post_id' => $post->ID,
                'score' => round($item['score'] * 100, 1),
                'post' => $post,
                'method' => $method
            );
            $added[$post->ID] = true;
        }

        // 足りない分は従来の文字一致で補う
        if (count($related_posts) < $max_posts) {
            foreach ($this->get_related_posts_by_similarity($post_id, $options) as $item) {
                if (count($related_posts) >= $max_posts) {
                    break;
                }
                if (isset($item['post_id']) && !isset($added[$item['post_id']])) {
                    $item['method'] = 'similarity';
                    $related_posts[] = $item;
                    $added[$item['post_id']] = true;
                }
            }
        }

        return $related_posts;
    }

    /**
     * GPT（有料）をいま呼んでよいか
     */
    private function may_call_gpt($options) {
        return !empty($options['allow_paid_api']) && !get_transient(self::GPT_BACKOFF);
    }

    private function start_gpt_backoff() {
        set_transient(self::GPT_BACKOFF, 1, 10 * MINUTE_IN_SECONDS);
    }

    /**
     * 予約の引数に使う選択肢を、型と並び順をそろえて取り出す
     * （wp_next_scheduled / wp_schedule_single_event は引数の md5(serialize()) で予約を見分けるため）
     */
    private function normalize_job_options($options) {
        $ints = function ($values) {
            $values = array_values(array_unique(array_map('intval', (array) $values)));
            sort($values);
            return $values;
        };
        $strings = function ($values) {
            $values = array_values(array_unique(array_map('strval', (array) $values)));
            sort($values);
            return $values;
        };

        return array(
            'max_posts' => max(1, min(20, (int) (isset($options['max_posts']) ? $options['max_posts'] : 5))),
            'post_types' => $strings(isset($options['post_types']) ? $options['post_types'] : array('post')),
            'filter_categories' => $ints(isset($options['filter_categories']) ? $options['filter_categories'] : array()),
            'search_methods' => $strings(isset($options['search_methods']) ? $options['search_methods'] : array()),
            'exclude_ids' => $ints(isset($options['exclude_ids']) ? $options['exclude_ids'] : array()),
            'min_score' => (int) (isset($options['min_score']) ? $options['min_score'] : 25),
        );
    }

    /**
     * GPT の選定をバックグラウンドで行う予約を入れる。
     * 記事ごとの印（GPT を呼んでから 10 分）とサイト全体の一時停止の印がある間は予約しない
     */
    private function schedule_gpt_refresh($post_id, $options) {
        $post_id = (int) $post_id;
        if ($post_id < 1 || get_transient(self::GPT_WAIT_PREFIX . $post_id) || get_transient(self::GPT_BACKOFF)) {
            return;
        }
        $args = array($post_id, $this->normalize_job_options($options));
        if (!wp_next_scheduled(self::GPT_HOOK, $args)) {
            wp_schedule_single_event(time(), self::GPT_HOOK, $args);
        }
    }

    /**
     * WP-Cron: GPT で関連記事を選び、暫定でない結果をキャッシュに書く
     */
    public function run_gpt_refresh($post_id, $job_options = array()) {
        $post_id = absint($post_id);
        if (!$post_id || !get_post($post_id)) {
            return;
        }
        // GPT を呼ぶ前に印を置く（失敗しても、この記事は 10 分間は呼ばない）
        set_transient(self::GPT_WAIT_PREFIX . $post_id, 1, 10 * MINUTE_IN_SECONDS);

        $options = $this->normalize_job_options(is_array($job_options) ? $job_options : array());
        $options['use_ai'] = true;
        $options['exclude_current'] = true;
        $options['allow_paid_api'] = true;

        $result = $this->get_related_posts($post_id, $options);
        if (!empty($result) && !$this->last_result_degraded) {
            $this->store_cache($post_id, $result, $options);
        }
    }

    /**
     * 本文への自動挿入で使う選び方の条件
     */
    public function get_auto_options($post_id) {
        $settings = kashiwazaki_seo_related_posts_get_post_settings($post_id);
        return array(
            'max_posts' => $settings['max_posts'],
            'use_ai' => $this->is_ai_enabled(),
            'post_types' => $settings['target_post_types'],
            'filter_categories' => $settings['filter_categories'],
            'search_methods' => $settings['search_methods'],
            'exclude_ids' => array(),
            'min_score' => 25,
        );
    }

    /**
     * 選び方の条件（件数・投稿タイプ・カテゴリ・除外など）を 1 つの文字列にする。
     * 条件が違う結果を取り違えないよう、キャッシュに添えて保存する
     */
    private function get_signature($options) {
        $use_ai = !empty($options['use_ai']) && $this->is_ai_enabled();
        return md5(wp_json_encode(array($use_ai, $this->normalize_job_options($options))));
    }

    /**
     * 条件が、その記事の自動挿入と同じか
     */
    public function is_auto_options($post_id, $options) {
        return $this->get_signature($options) === $this->get_signature($this->get_auto_options($post_id));
    }

    /**
     * 関連記事を取得する。同じ条件で作ったキャッシュが有効ならそれを返し、なければ選んで保存する
     */
    public function get_related_posts_cached($post_id, $options) {
        $cached = $this->read_cache($post_id, $options);
        if ($cached !== null) {
            return $cached;
        }
        $result = $this->get_related_posts($post_id, $options);
        // API の失敗・ベクトル未作成・GPT の選定待ちで暫定の結果になったときは保存しない（次の表示で作り直す）
        if (!empty($result) && !$this->last_result_degraded) {
            $this->store_cache($post_id, $result, $options);
        }
        return $result;
    }

    /**
     * 有効なキャッシュを読む。無い・期限切れ・見せられなくなった記事が混ざっているときは null
     */
    private function read_cache($post_id, $options) {
        $signature = $this->get_signature($options);
        $lifetime = max(1, absint(kashiwazaki_seo_related_posts_get_type_setting($post_id, 'cache_lifetime', 24))) * HOUR_IN_SECONDS;

        $items = null;
        if ($this->is_auto_options($post_id, $options)) {
            $stored_signature = get_post_meta($post_id, self::CACHE_SIGNATURE, true);
            // 以前の版で作ったキャッシュには条件の記録がない。自動挿入の条件で作ったものとして期限まで使う
            if ($stored_signature === '' || $stored_signature === $signature) {
                $items = get_post_meta($post_id, self::CACHE_RESULTS, true);
                $created = (int) get_post_meta($post_id, self::CACHE_TIMESTAMP, true);
            }
        } else {
            $variants = get_post_meta($post_id, self::CACHE_VARIANTS, true);
            if (is_array($variants) && isset($variants[$signature]['items'], $variants[$signature]['created'])) {
                $items = $variants[$signature]['items'];
                $created = (int) $variants[$signature]['created'];
            }
        }
        if (!is_array($items) || empty($items) || !$created || time() - $created >= $lifetime) {
            return null;
        }

        $related_posts = array();
        foreach ($items as $item) {
            $id = isset($item['post_id']) ? $item['post_id'] : (isset($item['id']) ? $item['id'] : 0);
            $post = $id ? get_post($id) : null;
            if (!kashiwazaki_seo_related_posts_is_listable($post)) {
                return null;
            }
            $related_posts[] = array(
                'post_id' => $post->ID,
                'score' => isset($item['score']) ? $item['score'] : 0,
                'post' => $post,
                'method' => isset($item['method']) ? $item['method'] : 'cached'
            );
        }
        return $related_posts;
    }

    /**
     * 関連記事の結果をキャッシュ（投稿メタ）に保存する。
     * 自動挿入と同じ条件の結果は記事に 1 つ、それ以外（パラメーター付きのショートコード・ウィジェット）は条件ごとに分けて残す
     */
    public function store_cache($post_id, $related_posts, $options) {
        $cache_data = array();
        foreach ($related_posts as $related_post) {
            $post_obj = isset($related_post['post']) ? $related_post['post'] : get_post($related_post['post_id']);
            if ($post_obj) {
                $cache_data[] = array(
                    'post_id' => $related_post['post_id'],
                    'title' => $post_obj->post_title,
                    'post_type' => $post_obj->post_type,
                    'date' => mysql2date('Y-m-d', $post_obj->post_date),
                    'score' => isset($related_post['score']) ? $related_post['score'] : 0,
                    'method' => isset($related_post['method']) ? $related_post['method'] : 'similarity',
                    'reason' => isset($related_post['reason']) ? $related_post['reason'] : ''
                );
            }
        }
        if (empty($cache_data)) {
            return;
        }

        $signature = $this->get_signature($options);
        if ($this->is_auto_options($post_id, $options)) {
            $label = !empty($options['use_ai']) ? $this->get_used_model_label() : '文字の一致（AI なし）';
            update_post_meta($post_id, self::CACHE_RESULTS, wp_slash($cache_data));
            update_post_meta($post_id, self::CACHE_TIMESTAMP, time());
            update_post_meta($post_id, self::CACHE_SIGNATURE, $signature);
            update_post_meta($post_id, self::CACHE_MODEL, $label);
            return;
        }

        $variants = get_post_meta($post_id, self::CACHE_VARIANTS, true);
        $variants = is_array($variants) ? $variants : array();
        unset($variants[$signature]);
        $variants[$signature] = array('created' => time(), 'items' => $cache_data);
        // 古い条件のものがたまり続けないよう、新しい方から決めた数だけ残す
        update_post_meta($post_id, self::CACHE_VARIANTS, wp_slash(array_slice($variants, -self::MAX_VARIANTS, null, true)));
    }

    /**
     * 記事のキャッシュを消す
     */
    public static function clear_cache($post_id) {
        foreach (self::cache_keys() as $key) {
            delete_post_meta($post_id, $key);
        }
    }

    /**
     * 全記事のキャッシュを消し、消した記事の数を返す
     */
    public static function clear_all_caches() {
        global $wpdb;
        $keys = self::cache_keys();
        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key IN (" . implode(',', array_fill(0, count($keys), '%s')) . ")",
            $keys
        ));
        foreach ($keys as $key) {
            delete_post_meta_by_key($key);
        }
        return $count;
    }

    public static function cache_keys() {
        return array(self::CACHE_RESULTS, self::CACHE_TIMESTAMP, self::CACHE_SIGNATURE, self::CACHE_MODEL, self::CACHE_VARIANTS);
    }

    /**
     * search_methodsの配列から検索戦略を決定
     */
    private function determine_search_method($search_methods) {
        if (empty($search_methods)) {
            return 'comprehensive';
        }

        // 選択された方法に基づいて戦略を決定
        $has_categories = in_array('categories', $search_methods);
        $has_tags = in_array('tags', $search_methods);
        $has_title = in_array('title', $search_methods);
        $has_excerpt = in_array('excerpt', $search_methods);
        $has_directory = in_array('directory', $search_methods);

        if ($has_categories && $has_tags) {
            return 'category_tag';
        } elseif ($has_categories && !$has_tags) {
            return 'category_only';
        } elseif ($has_tags && !$has_categories) {
            return 'tag_only';
        } elseif ($has_title) {
            return 'title_only';
        } elseif ($has_excerpt) {
            return 'excerpt_only';
        } elseif ($has_directory) {
            return 'path_based';
        } else {
            return 'comprehensive';
        }
    }

    private function get_candidate_posts($post_id, $options) {
        $current_post = get_post($post_id);
        if (!$current_post) {
            return array();
        }

        // search_methodsから検索方法を決定
        $search_methods = isset($options['search_methods']) ? $options['search_methods'] : array('tags', 'categories');
        $search_method = $this->determine_search_method($search_methods);
        $candidate_limit = get_option('kashiwazaki_seo_related_posts_candidate_limit', 100);

        if (empty($search_methods)) {
        }

        $candidates = array();

        switch ($search_method) {
            case 'category_tag':
                $candidates = $this->get_candidates_by_category_and_tag($post_id, $options, $candidate_limit);
                break;
            case 'category_only':
                $candidates = $this->get_candidates_by_category($post_id, $options, $candidate_limit);
                break;
            case 'tag_only':
                $candidates = $this->get_candidates_by_tag($post_id, $options, $candidate_limit);
                break;
            case 'title_only':
                $candidates = $this->get_candidates_by_title($post_id, $options, $candidate_limit);
                break;
            case 'excerpt_only':
                $candidates = $this->get_candidates_by_excerpt($post_id, $options, $candidate_limit);
                break;
            case 'path_based':
                $candidates = $this->get_candidates_by_path($post_id, $options, $candidate_limit);
                break;
            case 'comprehensive':
            default:
                $candidates = $this->get_candidates_comprehensive($post_id, $options, $candidate_limit);
                break;
        }

        // 除外の指定は、候補の集め方に関係なく効かせる
        if (!empty($options['exclude_ids'])) {
            $candidates = array_values(array_diff($candidates, array_map('intval', (array) $options['exclude_ids'])));
        }

        // カテゴリフィルタが指定されている場合、許可カテゴリに属する候補のみに絞る
        // （全ての検索方式に一律適用する）
        if (!empty($options['filter_categories'])) {
            $allowed_categories = $options['filter_categories'];
            $candidates = array_values(array_filter($candidates, function($candidate_id) use ($allowed_categories) {
                $post_categories = wp_get_post_categories($candidate_id);
                return !empty(array_intersect($post_categories, $allowed_categories));
            }));
        }

        return $candidates;
    }

    private function get_candidates_by_category_and_tag($post_id, $options, $limit) {
        $tags = wp_get_post_tags($post_id, array('fields' => 'ids'));
        $current_tags = wp_get_post_tags($post_id, array('fields' => 'names'));


        // 汎用的なタグを特定
        $generic_tags = array(
            'SEO', 'SEO対策', 'Google', '検索エンジン', 'ウェブサイト', 'コンテンツ', 'HTML',
            'WordPress', 'ブログ', '記事', '投稿', 'サイト', 'ページ', 'Web', 'インターネット',
            'おすすめ', 'まとめ', '紹介', '解説', '方法', '使い方', '初心者', '入門'
        );
        $specific_tags = array_diff($current_tags, $generic_tags);
        $generic_only_tags = array_intersect($current_tags, $generic_tags);


        $candidate_ids = array();

        // 1. 特定的なタグで検索（最優先）
        if (!empty($specific_tags)) {
            $specific_tag_ids = array();
            foreach ($specific_tags as $tag_name) {
                $tag = get_term_by('name', $tag_name, 'post_tag');
                if ($tag) {
                    $specific_tag_ids[] = $tag->term_id;
                }
            }

            if (!empty($specific_tag_ids)) {
                $args = array(
                    'post_type' => $options['post_types'],
                    'post_status' => 'publish',
                    'has_password' => false,
                    'posts_per_page' => $limit,
                    'post__not_in' => array($post_id),
                    'tax_query' => array(
                        array(
                            'taxonomy' => 'post_tag',
                            'field' => 'term_id',
                            'terms' => $specific_tag_ids,
                            'operator' => 'IN'
                        )
                    ),
                    'orderby' => 'date',
                    'order' => 'DESC'
                );

                $query = new WP_Query($args);
                $candidate_ids = wp_list_pluck($query->posts, 'ID');
            }
        }

        // 2. 特定的タグで足りない場合、汎用的タグで補完
        if (count($candidate_ids) < $limit && !empty($generic_only_tags)) {
            $generic_tag_ids = array();
            foreach ($generic_only_tags as $tag_name) {
                $tag = get_term_by('name', $tag_name, 'post_tag');
                if ($tag) {
                    $generic_tag_ids[] = $tag->term_id;
                }
            }

            if (!empty($generic_tag_ids)) {
                $args = array(
                    'post_type' => $options['post_types'],
                    'post_status' => 'publish',
                    'has_password' => false,
                    'posts_per_page' => $limit - count($candidate_ids),
                    'post__not_in' => array_merge(array($post_id), $candidate_ids),
                    'tax_query' => array(
                        array(
                            'taxonomy' => 'post_tag',
                            'field' => 'term_id',
                            'terms' => $generic_tag_ids,
                            'operator' => 'IN'
                        )
                    ),
                    'orderby' => 'date',
                    'order' => 'DESC'
                );

                $query = new WP_Query($args);
                $generic_candidates = wp_list_pluck($query->posts, 'ID');
                $candidate_ids = array_merge($candidate_ids, $generic_candidates);
            }
        }

        // 3. タグで足りない場合はカテゴリで補完
        if (count($candidate_ids) < $limit) {
            $categories = wp_get_post_categories($post_id);

            if (!empty($categories)) {
                $args = array(
                    'post_type' => $options['post_types'],
                    'post_status' => 'publish',
                    'has_password' => false,
                    'posts_per_page' => $limit - count($candidate_ids),
                    'post__not_in' => array_merge(array($post_id), $candidate_ids),
                    'tax_query' => array(
                        array(
                            'taxonomy' => 'category',
                            'field' => 'term_id',
                            'terms' => $categories,
                            'operator' => 'IN'
                        )
                    ),
                    'orderby' => 'date',
                    'order' => 'DESC'
                );

                $query = new WP_Query($args);
                $category_candidates = wp_list_pluck($query->posts, 'ID');
                $candidate_ids = array_merge($candidate_ids, $category_candidates);
            }
        }

        // 4. まだ足りない場合は同じ投稿タイプから補完
        if (count($candidate_ids) < $limit) {
            $args = array(
                'post_type' => $options['post_types'],
                'post_status' => 'publish',
                'has_password' => false,
                'posts_per_page' => $limit - count($candidate_ids),
                'post__not_in' => array_merge(array($post_id), $candidate_ids),
                'orderby' => 'date',
                'order' => 'DESC'
            );

            $query = new WP_Query($args);
            $fallback_candidates = wp_list_pluck($query->posts, 'ID');
            $candidate_ids = array_merge($candidate_ids, $fallback_candidates);
        }

        $candidate_ids = array_unique($candidate_ids);

        return $candidate_ids;
    }

    private function get_candidates_by_category($post_id, $options, $limit) {
        $categories = wp_get_post_categories($post_id);

        if (empty($categories)) {
            return array();
        }

        $args = array(
            'post_type' => $options['post_types'],
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => $limit,
            'post__not_in' => array($post_id),
            'category__in' => $categories,
            'orderby' => 'date',
            'order' => 'DESC'
        );

        // カテゴリフィルタが設定されている場合は適用
        if (!empty($options['filter_categories'])) {
            // 既存のcategory__inと filter_categories の交差を取る
            $filtered_categories = array_intersect($categories, $options['filter_categories']);
            if (empty($filtered_categories)) {
                // 交差がない場合は、filter_categories から検索
                $args['category__in'] = $options['filter_categories'];
            } else {
                $args['category__in'] = $filtered_categories;
            }
        }

        $query = new WP_Query($args);
        $candidate_ids = wp_list_pluck($query->posts, 'ID');
        return array_unique($candidate_ids);
    }

    private function get_candidates_by_tag($post_id, $options, $limit) {
        $tags = wp_get_post_tags($post_id, array('fields' => 'ids'));

        if (empty($tags)) {
            return array();
        }

        $args = array(
            'post_type' => $options['post_types'],
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => $limit,
            'post__not_in' => array($post_id),
            'tag__in' => $tags,
            'orderby' => 'date',
            'order' => 'DESC'
        );

        $query = new WP_Query($args);
        $candidate_ids = wp_list_pluck($query->posts, 'ID');
        return array_unique($candidate_ids);
    }

    private function get_candidates_by_path($post_id, $options, $limit) {
        $current_post_path = str_replace(home_url(), '', get_permalink($post_id));
        $current_segments = array_filter(explode('/', trim($current_post_path, '/')));

        if (empty($current_segments)) {
            return array();
        }

        $search_segment = $current_segments[0];

        $args = array(
            'post_type' => $options['post_types'],
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => $limit * 2,
            'post__not_in' => array($post_id),
            'orderby' => 'date',
            'order' => 'DESC'
        );

        $query = new WP_Query($args);
        $matching_posts = array();

        foreach ($query->posts as $post) {
            $post_path = str_replace(home_url(), '', get_permalink($post->ID));
            $post_segments = array_filter(explode('/', trim($post_path, '/')));

            if (!empty($post_segments) && $post_segments[0] === $search_segment) {
                $matching_posts[] = $post->ID;
                if (count($matching_posts) >= $limit) {
                    break;
                }
            }
        }

        return array_unique($matching_posts);
    }

    private function get_candidates_by_title($post_id, $options, $limit) {
        $current_post = get_post($post_id);
        if (!$current_post) {
            return array();
        }


        $title_words = $this->extract_keywords($current_post->post_title);

        if (empty($title_words)) {
            return array();
        }

        $search_terms = implode(' ', array_slice($title_words, 0, 3));

        $args = array(
            'post_type' => $options['post_types'],
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => $limit,
            'post__not_in' => array($post_id),
            's' => $search_terms,
            'orderby' => 'relevance',
            'order' => 'DESC'
        );

        $query = new WP_Query($args);
        $candidate_ids = wp_list_pluck($query->posts, 'ID');

        return array_unique($candidate_ids);
    }

    private function get_candidates_by_excerpt($post_id, $options, $limit) {
        $current_post = get_post($post_id);
        if (!$current_post) {
            return array();
        }

        $excerpt = !empty($current_post->post_excerpt) ? $current_post->post_excerpt : wp_trim_words(strip_tags($current_post->post_content), 30);
        $excerpt_words = $this->extract_keywords($excerpt);

        if (empty($excerpt_words)) {
            return array();
        }

        $args = array(
            'post_type' => $options['post_types'],
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => $limit,
            'post__not_in' => array($post_id),
            's' => implode(' ', array_slice($excerpt_words, 0, 5)),
            'orderby' => 'relevance',
            'order' => 'DESC'
        );

        $query = new WP_Query($args);
        $candidate_ids = wp_list_pluck($query->posts, 'ID');
        return array_unique($candidate_ids);
    }

    private function extract_keywords($text) {
        $original_text = $text;
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text);
        $words = preg_split('/\s+/', $text);

        $words = array_filter($words, function($word) {
            return mb_strlen($word) >= 2 && !$this->is_stop_word($word);
        });

        $keywords = array_unique($words);

        return $keywords;
    }

    private function is_stop_word($word) {
        $stop_words = array(
            'の', 'に', 'は', 'を', 'た', 'が', 'で', 'て', 'と', 'し', 'れ', 'さ', 'な', 'み', 'る', 'ます',
            'です', 'ある', 'いる', 'する', 'した', 'して', 'ない', 'から', 'まで', 'より', 'など', 'また',
            'この', 'その', 'あの', 'どの', 'ここ', 'そこ', 'あそこ', 'どこ', 'こう', 'そう', 'ああ', 'どう',
            'これ', 'それ', 'あれ', 'どれ', 'だ', 'である', 'だった', 'だろう', 'でしょう', 'かもしれない'
        );

        return in_array($word, $stop_words);
    }

    private function get_candidates_comprehensive($post_id, $options, $limit) {
        $category_candidates = $this->get_candidates_by_category($post_id, $options, intval($limit * 0.4));
        $tag_candidates = $this->get_candidates_by_tag($post_id, $options, intval($limit * 0.3));
        $path_candidates = $this->get_candidates_by_path($post_id, $options, intval($limit * 0.2));

        $remaining_limit = $limit - count($category_candidates) - count($tag_candidates) - count($path_candidates);
        $recent_candidates = array();

        if ($remaining_limit > 0) {
            $args = array(
                'post_type' => $options['post_types'],
                'post_status' => 'publish',
                'has_password' => false,
                'posts_per_page' => $remaining_limit,
                'post__not_in' => array_merge(array($post_id), $category_candidates, $tag_candidates, $path_candidates),
                'orderby' => 'date',
                'order' => 'DESC'
            );

            // カテゴリフィルタが設定されている場合は適用
            if (!empty($options['filter_categories'])) {
                $args['category__in'] = $options['filter_categories'];
            }

            $query = new WP_Query($args);
            $recent_candidates = wp_list_pluck($query->posts, 'ID');
        }

        $all_candidates = array_unique(array_merge($category_candidates, $tag_candidates, $path_candidates, $recent_candidates));
        return array_slice($all_candidates, 0, $limit);
    }

    private function extract_post_data($post) {
        $categories = wp_get_post_categories($post->ID, array('fields' => 'names'));
        // AI に渡す抜粋。日本語ロケールでは wp_trim_words() が「文字数」で切るため 30 だと 30 文字しか渡らない。文字数で 200 文字に揃える
        $plain = !empty($post->post_excerpt) ? $post->post_excerpt : strip_shortcodes($post->post_content);
        $plain = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($plain)));
        $excerpt = function_exists('mb_substr') ? mb_substr($plain, 0, 200, 'UTF-8') : substr($plain, 0, 600);

        $post_path = str_replace(home_url(), '', get_permalink($post->ID));
        $path_segments = array_filter(explode('/', trim($post_path, '/')));

        return array(
            'id' => $post->ID,
            'title' => $post->post_title,
            'excerpt' => $excerpt,
            'categories' => $categories,
            'tags' => wp_get_post_tags($post->ID, array('fields' => 'names')),
            'post_type' => $post->post_type,
            'path_segments' => $path_segments,
            'content_length' => strlen(strip_tags($post->post_content)),
            'publish_date' => $post->post_date
        );
    }

    private function is_ai_enabled() {
        return kashiwazaki_seo_related_posts_get_api_key() !== '';
    }

    /**
     * ランダムに記事を取得してAI候補を補完
     */
    private function get_random_posts($current_post_id, $options, $needed_count, $exclude_ids = array()) {
        if ($needed_count <= 0) {
            return array();
        }

        // 除外IDリストに現在の記事も追加し、重複を排除
        $exclude_ids[] = $current_post_id;
        if (!empty($options['exclude_ids'])) {
            $exclude_ids = array_merge($exclude_ids, array_map('intval', (array) $options['exclude_ids']));
        }
        $exclude_ids = array_unique($exclude_ids);


        $args = array(
            'post_type' => $options['post_types'],
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => $needed_count * 2, // 余裕を持って多めに取得
            'post__not_in' => $exclude_ids,
            'orderby' => 'rand', // ランダム順
            'fields' => 'ids' // IDのみ取得で高速化
        );

        // カテゴリフィルタ指定時は、許可カテゴリ内からのみランダム補完する
        if (!empty($options['filter_categories'])) {
            $args['category__in'] = $options['filter_categories'];
        }

        $query = new WP_Query($args);
        $random_post_ids = $query->posts;

        // 重複を排除してから必要な数だけ切り取り
        $random_post_ids = array_unique($random_post_ids);
        $final_random_ids = array_slice($random_post_ids, 0, $needed_count);


        return $final_random_ids;
    }
}
