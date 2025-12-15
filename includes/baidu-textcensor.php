<?php
/**
 * Baby WP 评论强化拦截插件 - 百度审核功能
 * 
 * @package Baby_WP_Comment_Filter
 * @author Paddy
 * @link https://www.paddysun.top/
 */

/**
 * 百度文本审核集成
 */

if (!defined('ABSPATH')) {
    exit;
}

class Baby_WP_Baidu_TextCensor {
    private $app_id;
    private $api_key;
    private $secret_key;
    private $options_key = 'baby_wp_baidu_textcensor';
    private static $encryption_key = null;
    
    public function __construct() {
        $options = get_option($this->options_key);
        $this->app_id = self::decrypt($options['app_id'] ?? '');
        $this->api_key = self::decrypt($options['api_key'] ?? '');
        $this->secret_key = self::decrypt($options['secret_key'] ?? '');
    }
    
    /**
     * 获取WordPress加密密钥
     */
    private static function get_encryption_key() {
        if (self::$encryption_key === null) {
            // 使用 WordPress 认证密钥
            $auth_key = defined('AUTH_KEY') ? AUTH_KEY : 'baby_wp_comment_filter_default';
            self::$encryption_key = hash('sha256', $auth_key, true);
        }
        return self::$encryption_key;
    }
    
    /**
     * 加密敏感数据
     */
    public static function encrypt($data) {
        if (empty($data)) {
            return '';
        }
        $cipher = 'AES-256-GCM';
        if (!in_array($cipher, openssl_get_cipher_methods())) {
            // 降级处理：如果不支持 GCM，使用 base64 + openssl
            return base64_encode('openssl:' . openssl_encrypt($data, 'AES-256-CBC', self::get_encryption_key(), OPENSSL_RAW_DATA, substr(self::get_encryption_key(), 0, 16)));
        }
        $iv = openssl_random_pseudo_bytes(12);
        $encrypted = openssl_encrypt($data, $cipher, self::get_encryption_key(), OPENSSL_RAW_DATA, $iv);
        $tag = '';
        openssl_encrypt($data, $cipher, self::get_encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $encrypted);
    }
    
    /**
     * 解密敏感数据
     */
    public static function decrypt($encrypted_data) {
        if (empty($encrypted_data)) {
            return '';
        }
        try {
            $data = base64_decode($encrypted_data, true);
            if ($data === false) {
                return $encrypted_data;
            }
            
            // 检查是否为降级格式
            if (strpos($data, 'openssl:') === 0) {
                return openssl_decrypt(substr($data, 8), 'AES-256-CBC', self::get_encryption_key(), OPENSSL_RAW_DATA, substr(self::get_encryption_key(), 0, 16));
            }
            
            $cipher = 'AES-256-GCM';
            if (!in_array($cipher, openssl_get_cipher_methods())) {
                return $data;
            }
            
            $iv = substr($data, 0, 12);
            $tag = substr($data, 12, 16);
            $encrypted = substr($data, 28);
            
            return openssl_decrypt($encrypted, $cipher, self::get_encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
        } catch (Exception $e) {
            return '';
        }
    }
    
    public function check_text($content, $email = '', $ip = '') {
        require_once BABY_WP_COMMENT_FILTER_PLUGIN_DIR . 'includes/lib/AipBase.php';
        
        $client = new \Luffy\TextCensor\AipBase($this->app_id, $this->api_key, $this->secret_key);
        $result = $client->textCensorUserDefined($content, $email, $ip);
        
        return $this->parse_result($result);
    }
        
    private function parse_result($result) {
        // 统一错误响应格式
        $base_error = [
            'status' => 'error',
            'is_error' => true,
            'error_source' => 'baidu_api',
            'message' => '内容审核服务暂不可用'
        ];

        // 确保数据结构完整
        if (!isset($result['conclusionType'])) {
            return array_merge($base_error, [
                'message' => '无效的API响应格式',
                'error_info' => $result
            ]);
        }

        switch ($result['conclusionType']) {
            case 1: // 通过
                return ['status' => 'success'];
                
            case 2: // 不通过
                return [
                    'status' => 'rejected',
                    'message' => '' . ($result['data'][0]['msg'] ?? ''),
                    'violations' => $result['data'] ?? []
                ];
                
            case 3:// 嫌疑
            case 4:// 失败
                return [
                    'status' => 'pending',
                    'message' => '评论需要人工审核',
                    'reason' => '内容存疑'
                ];
                
            default: // 其他情况
                return array_merge($base_error, [
                    'message' => '未知的审核状态: ' . $result['conclusionType'],
                    'error_info' => $result
                ]);
        }
    }


    
    public static function register_settings() {
        register_setting('baby_wp_comment_filter_settings', 'baby_wp_baidu_textcensor', [
            'sanitize_callback' => [__CLASS__, 'sanitize_options']
        ]);
        
        add_settings_section(
            'baby_wp_textcensor_section',
            '百度文本审核设置',
            [__CLASS__, 'section_callback'],
            'baby-wp-comment-filter'
        );
        
        add_settings_field(
            'baidu_app_id',
            'AppID',
            [__CLASS__, 'app_id_callback'],
            'baby-wp-comment-filter',
            'baby_wp_textcensor_section'
        );
        
        add_settings_field(
            'baidu_api_key',
            'API Key',
            [__CLASS__, 'api_key_callback'],
            'baby-wp-comment-filter',
            'baby_wp_textcensor_section'
        );
        
        add_settings_field(
            'baidu_secret_key',
            'Secret Key',
            [__CLASS__, 'secret_key_callback'],
            'baby-wp-comment-filter',
            'baby_wp_textcensor_section'
        );
    }
    
    public static function sanitize_options($input) {
        $sanitized = [];
        $current = get_option('baby_wp_baidu_textcensor', []);
        
        // 处理密钥更新
        $sanitized['app_id'] = self::smart_encrypt_key(
            $input['app_id'] ?? '',
            $current['app_id'] ?? ''
        );
        
        $sanitized['api_key'] = self::smart_encrypt_key(
            $input['api_key'] ?? '',
            $current['api_key'] ?? ''
        );
        
        $sanitized['secret_key'] = self::smart_encrypt_key(
            $input['secret_key'] ?? '',
            $current['secret_key'] ?? ''
        );
        
        return $sanitized;
    }
    
    /**
     * 密钥保存/更新处理
     * 1. 用户输入为空 → 存储空值（清空密钥）
     * 2. 用户输入 = 数据库原值 → 保持原加密值（不重复加密）
     * 3. 用户输入 ≠ 数据库原值 → 重新加密新值
     */
    private static function smart_encrypt_key($user_input, $encrypted_value) {
        $user_input = sanitize_text_field($user_input);
        
        // 情况1：用户留空 → 清空
        if (empty($user_input)) {
            return '';
        }
        
        // 情况2：获取数据库原值（解密）
        $original_value = self::decrypt($encrypted_value);
        
        // 情况3：比较
        if ($user_input === $original_value) {
            // 用户输入和原值相同，保持原加密值，防止重复加密
            return $encrypted_value;
        } else {
            // 用户输入不同，重新加密
            return self::encrypt($user_input);
        }
    }
    
    public static function section_callback() {
        echo '<p>填写完成后点击保存启用，进行自动化拒绝和审批。任一行留空再次保存即可禁用此功能。</p>';
        echo '<p><strong>💡 使用说明</strong>：<br>
        1. AppID、API Key、Secret Key在百度 AI 控制台的 <a target="_blank" href="https://console.bce.baidu.com/ai/?fromai=1#/ai/antiporn/app/list">产品服务 - 内容审核 - 应用列表</a> 创建应用后获取；<br>
        2. 填写错误或额度耗尽。会导致所有评论进入待审, 可通过“统计信息-报错次数”检查，正常情况应该为0；<br>
        3. 百度有默认审核策略，如果误杀严重，或希望调整，请进入 <a target="_blank" href="https://ai.baidu.com/censoring#/strategylist">内容审核平台创建自定义规则</a> 进行修改策略；<br>

        此项功能基于 <a target="_blank" href="https://github.com/sy-records/wp-baidu-textcensor">wp-baidu-textcensor</a> 二次开发; <br>
        </p>';
        // 连接到 GitHub 页面？
        // 4. 如有问题请至 <a target="_blank" href="">GitHub</a> 查看使用说明或至沈唁志博客 <a target="_blank" href="https://qq52o.me/2720.html">插件发布页</a> 留言反馈; <br>
    }
    
    public static function app_id_callback() {
        $options = get_option('baby_wp_baidu_textcensor');
        $is_configured = !empty($options['app_id'] ?? '');
        
        if ($is_configured) {
            echo '<input type="password" name="baby_wp_baidu_textcensor[app_id]" placeholder="已配置，留空且再次保存则禁用此功能" class="regular-text">';
        } else {
            echo '<input type="text" name="baby_wp_baidu_textcensor[app_id]" placeholder="请输入 App ID" class="regular-text">';
        }
    }
    
    public static function api_key_callback() {
        $options = get_option('baby_wp_baidu_textcensor');
        $is_configured = !empty($options['api_key'] ?? '');
        
        if ($is_configured) {
            echo '<input type="password" name="baby_wp_baidu_textcensor[api_key]" placeholder="已配置，留空且再次保存则禁用此功能" class="regular-text">';
        } else {
            echo '<input type="text" name="baby_wp_baidu_textcensor[api_key]" placeholder="请输入 API Key" class="regular-text">';
        }
    }
    
    public static function secret_key_callback() {
        $options = get_option('baby_wp_baidu_textcensor');
        $is_configured = !empty($options['secret_key'] ?? '');
        
        if ($is_configured) {
            echo '<input type="password" name="baby_wp_baidu_textcensor[secret_key]" placeholder="已配置，留空且再次保存则禁用此功能" class="regular-text">';
        } else {
            echo '<input type="text" name="baby_wp_baidu_textcensor[secret_key]" placeholder="请输入 Secret Key" class="regular-text">';
        }
    }
}
