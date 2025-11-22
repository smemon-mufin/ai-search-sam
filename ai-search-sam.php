<?php
/*
Plugin Name: AI Search Sam (Custom)
Description: Semantic AI search + Chat answers using OpenAI embeddings and chat completions. Minimal plugin for customization.
Version: 1.0
Author: Sam
*/

if (!defined('ABSPATH')) exit;

class AI_Search_WP {
    private $table;
    private $option_key = 'ai_search_wp_options';

    public function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . 'ai_search_embeddings';

        register_activation_hook(__FILE__, [$this, 'activate']);
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_post_ai_search_index', [$this, 'process_index_request']);
        add_action('rest_api_init', [$this, 'register_rest_routes']);
        add_action('wp_ajax_ai_search_frontend', [$this, 'ajax_frontend_search']);
        add_action('init', [$this, 'maybe_process_cron']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend']);
    }

    public function activate() {
        $this->create_table();
    }

    private function create_table() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE IF NOT EXISTS {$this->table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) unsigned NOT NULL,
            embedding longtext NOT NULL,
            snippet text NOT NULL,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY post_id (post_id)
        ) $charset_collate;";
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }

    public function admin_menu() {
        add_options_page('AI Search', 'AI Search', 'manage_options', 'ai-search-wp', [$this, 'settings_page']);
        register_setting('ai_search_wp_group', $this->option_key);
    }

    public function enqueue_admin($hook) {
        if ($hook !== 'settings_page_ai-search-wp') return;
        wp_enqueue_script('ai-search-admin', plugin_dir_url(__FILE__) . 'assets/admin.js', ['jquery'], null, true);
    }

    public function enqueue_frontend() {
        wp_enqueue_script('ai-search-frontend', plugin_dir_url(__FILE__) . 'assets/frontend.js', ['jquery'], null, true);
        wp_localize_script('ai-search-frontend', 'aiSearchWP', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'rest_url' => rest_url('ai-search/v1/search'),
            'nonce' => wp_create_nonce('wp_rest')
        ]);
    }

    public function settings_page() {
        if (!current_user_can('manage_options')) return;
        $opts = get_option($this->option_key, [
            'openai_key' => '',
            'embed_model' => 'text-embedding-3-small',
            'chat_model' => 'gpt-4o-mini',
            'top_k' => 5,
            'chunk_len' => 1000
        ]);
        ?>
        <div class="wrap">
            <h1>AI Search Settings</h1>
            <form method="post" action="options.php">
                <?php settings_fields('ai_search_wp_group'); do_settings_sections('ai_search_wp_group'); ?>
                <table class="form-table">
                    <tr>
                        <th>OpenAI API Key</th>
                        <td><input style="width:420px" type="password" name="<?php echo $this->option_key; ?>[openai_key]" value="<?php echo esc_attr($opts['openai_key']); ?>" /></td>
                    </tr>
                    <tr>
                        <th>Embedding model</th>
                        <td><input type="text" name="<?php echo $this->option_key; ?>[embed_model]" value="<?php echo esc_attr($opts['embed_model']); ?>" /></td>
                    </tr>
                    <tr>
                        <th>Chat model</th>
                        <td><input type="text" name="<?php echo $this->option_key; ?>[chat_model]" value="<?php echo esc_attr($opts['chat_model']); ?>" /></td>
                    </tr>
                    <tr>
                        <th>Top K results</th>
                        <td><input type="number" name="<?php echo $this->option_key; ?>[top_k]" value="<?php echo esc_attr($opts['top_k']); ?>" min="1" max="20" /></td>
                    </tr>
                </table>
                <?php submit_button('Save Settings'); ?>
            </form>

            <h2>Indexing</h2>
            <p>Click below to (re)index all published posts and pages (this will call OpenAI for each post).</p>
            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                <?php wp_nonce_field('ai_search_index_now'); ?>
                <input type="hidden" name="action" value="ai_search_index">
                <?php submit_button('Index content now'); ?>
            </form>

            <h2>Quick Frontend Example</h2>
            <p>Paste this markup into a page or template to show a search box that queries the AI Search REST endpoint:</p>
            <pre style="background:#f7f7f7;padding:10px;">
&lt;div id="ai-search-widget"&gt;
  &lt;input id="ai-search-q" placeholder="Ask about my site..." /&gt;
  &lt;button id="ai-search-btn"&gt;Search&lt;/button&gt;
  &lt;div id="ai-search-results"&gt;&lt;/div&gt;
&lt;/div&gt;
            </pre>
        </div>
        <?php
    }

    public function maybe_process_cron() {
        add_action('admin_post_ai_search_index', [$this, 'process_index_request']);
    }

    public function process_index_request() {
        if (!current_user_can('manage_options')) wp_die('No permission');
        check_admin_referer('ai_search_index_now');
        $this->index_all_posts();
        wp_redirect(admin_url('options-general.php?page=ai-search-wp&indexed=1'));
        exit;
    }

    public function register_rest_routes() {
        register_rest_route('ai-search/v1', '/search', [
            'methods' => 'POST',
            'callback' => [$this, 'rest_search'],
            'permission_callback' => '__return_true'
        ]);
    }

    public function ajax_frontend_search() {
        if (!isset($_POST['q'])) wp_send_json_error('No query');
        $query = sanitize_text_field($_POST['q']);
        $resp = $this->do_search_and_answer($query);
        if (is_wp_error($resp)) wp_send_json_error($resp->get_error_message());
        wp_send_json_success($resp);
    }

    public function rest_search($request) {
        $body = $request->get_json_params();
        if (empty($body['q'])) return new WP_Error('no_query', 'Query is required', ['status' => 400]);
        $q = sanitize_text_field($body['q']);
        $resp = $this->do_search_and_answer($q);
        if (is_wp_error($resp)) return $resp;
        return rest_ensure_response($resp);
    }

    private function do_search_and_answer($query) {
        $opts = get_option($this->option_key);
        if (empty($opts['openai_key'])) return new WP_Error('no_key', 'OpenAI API key not set in settings', ['status' => 500]);

        $embed = $this->get_embedding($query, $opts['embed_model'], $opts['openai_key']);
        if (is_wp_error($embed)) return $embed;

        $top = $this->find_similar_posts($embed, isset($opts['top_k']) ? intval($opts['top_k']) : 5);
        if (empty($top)) return ['answer' => '', 'sources' => []];

        $context_texts = [];
        foreach ($top as $item) {
            $context_texts[] = "TITLE: {$item['title']}\nSNIPPET: {$item['snippet']}\nURL: {$item['url']}\n";
        }

        $prompt = "You are an assistant. A user asked: \"{$query}\"\n\nUse the following site snippets as context to produce a concise, helpful answer and include which pages were used as sources:\n\n" . implode("\n---\n", $context_texts) . "\n\nAnswer:";
        $answer = $this->chat_completion($prompt, $opts['chat_model'], $opts['openai_key']);
        if (is_wp_error($answer)) return $answer;

        return [
            'answer' => $answer,
            'sources' => $top
        ];
    }

    private function get_embedding($text, $model, $api_key) {
        $body = [
            'input' => $text,
            'model' => $model
        ];
        $resp = wp_remote_post('https://api.openai.com/v1/embeddings', [
            'headers' => [
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type' => 'application/json'
            ],
            'body' => wp_json_encode($body),
            'timeout' => 30
        ]);
        if (is_wp_error($resp)) return $resp;
        $code = wp_remote_retrieve_response_code($resp);
        $b = json_decode(wp_remote_retrieve_body($resp), true);
        if ($code !== 200 || empty($b['data'][0]['embedding'])) {
            // return new WP_Error('embed_error', 'Embedding API error: ' . wp_remote_retrieve_body($resp));
            $body = wp_remote_retrieve_body($resp);
if (strpos($body, 'insufficient_quota') !== false) {
    return new WP_Error('embed_error', 'OpenAI quota exceeded — add billing to API account.');
}
return new WP_Error('embed_error', 'Embedding API error: ' . $body);
        }
        return $b['data'][0]['embedding'];
    }

    private function chat_completion($prompt, $model, $api_key) {
        $body = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => 'You are a helpful assistant that uses provided context to answer.'],
                ['role' => 'user', 'content' => $prompt]
            ],
            'max_tokens' => 500,
            'temperature' => 0.2
        ];
        $resp = wp_remote_post('https://api.openai.com/v1/chat/completions', [
            'headers' => [
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type' => 'application/json'
            ],
            'body' => wp_json_encode($body),
            'timeout' => 60
        ]);
        if (is_wp_error($resp)) return $resp;
        $code = wp_remote_retrieve_response_code($resp);
        $b = json_decode(wp_remote_retrieve_body($resp), true);
        if ($code !== 200 || empty($b['choices'][0]['message']['content'])) {
            return new WP_Error('chat_error', 'Chat API error: ' . wp_remote_retrieve_body($resp));
        }
        return $b['choices'][0]['message']['content'];
    }

    private function find_similar_posts($query_embedding, $top_k = 5) {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT post_id, embedding, snippet FROM {$this->table} WHERE embedding IS NOT NULL", ARRAY_A);
        if (empty($rows)) return [];

        $scores = [];
        foreach ($rows as $r) {
            $emb = json_decode($r['embedding'], true);
            if (!is_array($emb)) continue;
            $sim = $this->cosine_similarity($query_embedding, $emb);
            $scores[] = [
                'post_id' => intval($r['post_id']),
                'score' => $sim,
                'snippet' => $r['snippet']
            ];
        }
        usort($scores, function($a,$b){ return $b['score'] <=> $a['score']; });
        $top = array_slice($scores, 0, $top_k);
        $out = [];
        foreach ($top as $t) {
            $p = get_post($t['post_id']);
            if (!$p) continue;
            $out[] = [
                'post_id' => $t['post_id'],
                'score' => $t['score'],
                'title' => get_the_title($t['post_id']),
                'url' => get_permalink($t['post_id']),
                'snippet' => $t['snippet']
            ];
        }
        return $out;
    }

    private function cosine_similarity($a, $b) {
        $dot = 0.0; $na = 0.0; $nb = 0.0;
        $len = min(count($a), count($b));
        for ($i=0; $i < $len; $i++) {
            $dot += ($a[$i] * $b[$i]);
            $na += ($a[$i] * $a[$i]);
            $nb += ($b[$i] * $b[$i]);
        }
        if ($na == 0 || $nb == 0) return 0;
        return $dot / (sqrt($na) * sqrt($nb));
    }

    public function index_all_posts() {
        set_time_limit(30000);
        $opts = get_option($this->option_key);
        if (empty($opts['openai_key'])) return new WP_Error('no_key', 'OpenAI API key not set');
        // $args = ['post_type' => ['post','page'], 'post_status' => 'publish', 'posts_per_page' => -1];
        $args = [
    'post_type' => 'open-ups',   // your CPT slug
    'post_status' => 'publish',
    'posts_per_page' => -1
];
         $posts = get_posts($args);
         
        
        foreach ($posts as $p) {
            $this->index_post($p->ID, $opts);
            //sleep(1);
            usleep(200000);
        }
        return true;
    }

    public function index_post($post_id, $opts = null) {
        if (!$opts) $opts = get_option($this->option_key);
        $post = get_post($post_id);
        if (!$post) return;

        $content = wp_strip_all_tags($post->post_content);
        $snippet = mb_substr($content, 0, 800);
        $to_embed = $post->post_title . "\\n\\n" . $snippet;

        $embed = $this->get_embedding($to_embed, $opts['embed_model'], $opts['openai_key']);
        if (is_wp_error($embed)) return $embed;

        global $wpdb;
        $data = [
            'post_id' => $post_id,
            'embedding' => wp_json_encode($embed),
            'snippet' => $snippet,
            'updated_at' => current_time('mysql', 1)
        ];
        $format = ['%d', '%s', '%s', '%s'];
        $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table} WHERE post_id = %d", $post_id));
        if ($existing) {
            $wpdb->update($this->table, $data, ['post_id' => $post_id], $format, ['%d']);
        } else {
            $wpdb->insert($this->table, $data, $format);
        }
        return true;
    }
}

new AI_Search_WP();
