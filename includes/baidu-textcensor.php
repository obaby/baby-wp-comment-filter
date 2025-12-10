<?php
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
    
    public function __construct() {
        $options = get_option($this->options_key);
        $this->app_id = $options['app_id'] ?? '';
        $this->api_key = $options['api_key'] ?? '';
        $this->secret_key = $options['secret_key'] ?? '';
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
        $sanitized['app_id'] = sanitize_text_field($input['app_id'] ?? '');
        $sanitized['api_key'] = sanitize_text_field($input['api_key'] ?? '');
        $sanitized['secret_key'] = sanitize_text_field($input['secret_key'] ?? '');
        return $sanitized;
    }
    
    public static function section_callback() {
        echo '<p>填写完成后起用，任一行留空留空禁用，进行自动化拒绝和审批。<br>获取API密钥: <a href="https://console.bce.baidu.com/ai/?fromai=1#/ai/antiporn/app/list" target="_blank">百度AI控制台</a></p>';
        echo '<p><strong>使用提示</strong>：<br>
        1. AppID、API Key、Secret Key在百度 AI 控制台的 <a target="_blank" href="https://console.bce.baidu.com/ai/?fromai=1#/ai/antiporn/app/list">产品服务 / 内容审核 - 应用列表</a> 创建应用后获取；<br>
        2. AppID填写错误或资源耗尽会导致所有评论进入待审, 停用请任一行留空
        3. 百度有默认审核策略，如果误杀严重，请进入 <a target="_blank" href="https://ai.baidu.com/censoring#/strategylist">内容审核平台创建自定义规则</a> 进行修改策略；<br>
        
        此项功能基于 <a target="_blank" href="https://github.com/sy-records/wp-baidu-textcensor">wp-baidu-textcensor</a> 二次开发; <br>
        </p>';
        // 连接到 GitHub 页面？
        // 4. 如有问题请至 <a target="_blank" href="">GitHub</a> 查看使用说明或至沈唁志博客 <a target="_blank" href="https://qq52o.me/2720.html">插件发布页</a> 留言反馈; <br>
    }
    
    public static function app_id_callback() {
        $options = get_option('baby_wp_baidu_textcensor');
        $value = $options['app_id'] ?? '';
        echo '<input type="text" name="baby_wp_baidu_textcensor[app_id]" value="' . esc_attr($value) . '" class="regular-text">';
    }
    
    public static function api_key_callback() {
        $options = get_option('baby_wp_baidu_textcensor');
        $value = $options['api_key'] ?? '';
        echo '<input type="text" name="baby_wp_baidu_textcensor[api_key]" value="' . esc_attr($value) . '" class="regular-text">';
    }
    
    public static function secret_key_callback() {
        $options = get_option('baby_wp_baidu_textcensor');
        $value = $options['secret_key'] ?? '';
        echo '<input type="text" name="baby_wp_baidu_textcensor[secret_key]" value="' . esc_attr($value) . '" class="regular-text">';
    }
}
