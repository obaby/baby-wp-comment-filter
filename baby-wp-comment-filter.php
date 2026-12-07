<?php
/**
 * Plugin Name: Baby WP 评论强化拦截插件
 * Plugin URI: https://h4ck.org.cn
 * Description: 一个强大的WordPress评论过滤插件，支持字数限制、中文检测、关键词过滤自动审核等功能
 * Version: 1.1.0
 * Author: obaby
 * Author URI: https://h4ck.org.cn
 * License: GPL v2 or later
 * Text Domain: baby-wp-comment-filter
 * Domain Path: /languages
 * Requires at least: 5.5+
 * Tested up to: 6.8.2
 * Requires PHP: 7.4+
 * Network: false
 */

// 防止直接访问
if (!defined('ABSPATH')) {
    exit;
}

// 定义插件常量
define('BABY_WP_COMMENT_FILTER_VERSION', '1.1.0');
define('BABY_WP_COMMENT_FILTER_PLUGIN_FILE', plugin_dir_path(__FILE__));
define('BABY_WP_COMMENT_FILTER_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('BABY_WP_COMMENT_FILTER_PLUGIN_URL', plugin_dir_url(__FILE__));

/**
 * 主插件类
 */
class Baby_WP_Comment_Filter {
    /**
     * 插件实例
     */
    private static $instance = null;

    private $baidu_censor;
    
    /**
     * 获取插件实例
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * 构造函数
     */
    private function __construct() {
        $this->init_hooks();
        $this->load_dependencies();
        $this->baidu_censor = new Baby_WP_Baidu_TextCensor();
    }
    
    /**
     * 初始化钩子
     */
    private function init_hooks() {
        add_action('init', array($this, 'init'));
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_filter('preprocess_comment', array($this, 'filter_comment'));
        add_action('wp_ajax_baby_wp_reset_stats', array($this, 'ajax_reset_stats'));
    }
    
    /**
     * 加载依赖文件
     */
    private function load_dependencies() {
        require_once BABY_WP_COMMENT_FILTER_PLUGIN_DIR . 'includes/helper-functions.php';
        require_once BABY_WP_COMMENT_FILTER_PLUGIN_DIR . 'includes/baidu-textcensor.php';
        require_once BABY_WP_COMMENT_FILTER_PLUGIN_DIR . 'includes/lib/AipBase.php';
    }
    
    /**
     * 初始化插件
     */
    public function init() {
        // 加载文本域
        load_plugin_textdomain('baby-wp-comment-filter', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }
    
    /**
     * 添加管理菜单
     */
    public function add_admin_menu() {
        add_options_page(
            'Baby WP 评论设置',
            '🛡️评论拦截设置🈲',
            'manage_options',
            'baby-wp-comment-filter',
            array($this, 'admin_page')
        );
    }
    
    /**
     * 注册设置
     */
    public function register_settings() {
        register_setting('baby_wp_comment_filter_settings', 'baby_wp_comment_filter_options', array($this, 'sanitize_options'));
        
        add_settings_section(
            'baby_wp_comment_filter_main',
            '评论过滤设置',
            array($this, 'settings_section_callback'),
            'baby-wp-comment-filter'
        );
        
        // 最少字数设置
        add_settings_field(
            'min_length',
            '最少字数',
            array($this, 'min_length_callback'),
            'baby-wp-comment-filter',
            'baby_wp_comment_filter_main'
        );
        
        // 最多字数设置
        add_settings_field(
            'max_length',
            '最多字数',
            array($this, 'max_length_callback'),
            'baby-wp-comment-filter',
            'baby_wp_comment_filter_main'
        );
        
        // 是否要求中文
        add_settings_field(
            'require_chinese',
            '要求包含中文',
            array($this, 'require_chinese_callback'),
            'baby-wp-comment-filter',
            'baby_wp_comment_filter_main'
        );
        
        // 自定义禁止关键词
        add_settings_field(
            'custom_banned_words',
            '自定义禁止关键词',
            array($this, 'custom_banned_words_callback'),
            'baby-wp-comment-filter',
            'baby_wp_comment_filter_main'
        );     
        
        // 使用WordPress设置的关键词
        add_settings_field(
            'use_wp_keywords',
            '使用WordPress讨论设置的关键词',
            array($this, 'use_wp_keywords_callback'),
            'baby-wp-comment-filter',
            'baby_wp_comment_filter_main'
        );
        
        // 错误消息设置
        add_settings_field(
            'error_messages',
            '错误消息设置',
            array($this, 'error_messages_callback'),
            'baby-wp-comment-filter',
            'baby_wp_comment_filter_main'
        );
        
        // 错误标题设置
        add_settings_field(
            'error_titles',
            '错误标题设置',
            array($this, 'error_titles_callback'),
            'baby-wp-comment-filter',
            'baby_wp_comment_filter_main'
        );

        // 启用、注册百度文本审核设置
        Baby_WP_Baidu_TextCensor::register_settings();   

    }
    
    /**
     * 设置部分回调
     */
    public function settings_section_callback() {
        echo '<p>配置评论过滤规则，让评论更加规范和安全。</p>';
    }
    
    /**
     * 清理和验证设置选项
     */
    public function sanitize_options($input) {
        $sanitized = array();
        
        // 处理复选框字段 - 如果未勾选，则设置为0
        $checkbox_fields = array('require_chinese', 'use_wp_keywords');
        foreach ($checkbox_fields as $field) {
            $sanitized[$field] = isset($input[$field]) ? 1 : 0;
        }
        
        // 处理数字字段
        if (isset($input['min_length'])) {
            $sanitized['min_length'] = max(0, intval($input['min_length']));
        }
        
        if (isset($input['max_length'])) {
            $sanitized['max_length'] = max(1, intval($input['max_length']));
        }
        
        // 处理文本字段 - 验证关键词
        if (isset($input['custom_banned_words'])) {
            $sanitized['custom_banned_words'] = sanitize_textarea_field($input['custom_banned_words']);
        }
        
        // 处理错误消息
        if (isset($input['error_messages']) && is_array($input['error_messages'])) {
            $sanitized['error_messages'] = array();
            foreach ($input['error_messages'] as $key => $message) {
                $sanitized['error_messages'][sanitize_key($key)] = sanitize_textarea_field($message);
            }
        }
        
        // 处理错误标题
        if (isset($input['error_titles']) && is_array($input['error_titles'])) {
            $sanitized['error_titles'] = array();
            foreach ($input['error_titles'] as $key => $title) {
                $sanitized['error_titles'][sanitize_key($key)] = sanitize_text_field($title);
            }
        }
        
        return $sanitized;
    }
    
    /**
     * 最少字数回调
     */
    public function min_length_callback() {
        $options = get_option('baby_wp_comment_filter_options');
        $value = isset($options['min_length']) ? $options['min_length'] : 0;
        echo '<input type="number" name="baby_wp_comment_filter_options[min_length]" value="' . esc_attr($value) . '" min="0" />';
        echo '<p class="description">设置评论的最少字数，0表示不限制</p>';
    }
    
    /**
     * 最多字数回调
     */
    public function max_length_callback() {
        $options = get_option('baby_wp_comment_filter_options');
        $value = isset($options['max_length']) ? $options['max_length'] : 1800;
        echo '<input type="number" name="baby_wp_comment_filter_options[max_length]" value="' . esc_attr($value) . '" min="1" />';
        echo '<p class="description">设置评论的最多字数</p>';
    }
    
    /**
     * 要求中文回调
     */
    public function require_chinese_callback() {
        $options = get_option('baby_wp_comment_filter_options');
        $value = isset($options['require_chinese']) ? $options['require_chinese'] : 1;
        echo '<input type="checkbox" name="baby_wp_comment_filter_options[require_chinese]" value="1" ' . checked(1, $value, false) . ' />';
        echo '<p class="description">勾选后，评论必须包含中文字符</p>';
    }
    
    /**
     * 自定义禁止关键词回调
     */
    public function custom_banned_words_callback() {
        $options = get_option('baby_wp_comment_filter_options');
        $value = isset($options['custom_banned_words']) ? $options['custom_banned_words'] : '';
        echo '<textarea name="baby_wp_comment_filter_options[custom_banned_words]" rows="5" cols="50">' . esc_textarea($value) . '</textarea>';
        echo '<p class="description">每行一个关键词，支持正则表达式</p>';
    }
    
    /**
     * 使用WordPress关键词回调
     */
    public function use_wp_keywords_callback() {
        $options = get_option('baby_wp_comment_filter_options');
        $value = isset($options['use_wp_keywords']) ? $options['use_wp_keywords'] : 1;
        echo '<input type="checkbox" name="baby_wp_comment_filter_options[use_wp_keywords]" value="1" ' . checked(1, $value, false) . ' />';
        echo '<p class="description">勾选后，将使用WordPress后台"讨论设置"中的禁止关键词</p>';
        
        // 添加跳转到WordPress讨论设置页面的链接
        $discussion_url = admin_url('options-discussion.php');
        echo '<p><a href="' . esc_url($discussion_url) . '" target="_blank" class="button button-secondary" style="margin-top: 5px;">📝 前往WordPress讨论设置</a></p>';
        
        // 显示当前WordPress设置的关键词
        $wp_keywords = baby_wp_get_disallowed_comment_keys();
        if (!empty($wp_keywords)) {
            echo '<div style="margin-top: 10px; padding: 10px; background: #f8f9fa; border-left: 3px solid #0073aa; border-radius: 3px;">';
            echo '<p style="margin: 0 0 8px 0; font-style: italic; color: #666; font-size: 13px;"><strong>📋 当前WordPress禁止关键词：</strong></p>';
            echo '<ul style="margin: 0; padding-left: 20px;">';
            foreach ($wp_keywords as $keyword) {
                echo '<li style="margin: 2px 0; font-size: 13px;">' . esc_html($keyword) . '</li>';
            }
            echo '</ul>';
            echo '</div>';
        } else {
            echo '<div style="margin-top: 10px; padding: 10px; background: #fff3cd; border-left: 3px solid #ffc107; border-radius: 3px;">';
            echo '<p style="margin: 0; font-style: italic; color: #856404; font-size: 13px;"><em>💡 当前没有设置WordPress禁止关键词</em></p>';
            echo '</div>';
        }
    }
    
    /**
     * 错误消息回调
     */
    public function error_messages_callback() {
        // 使用辅助函数获取消息
        $messages = baby_wp_get_error_messages();
        $default_messages = baby_wp_get_default_error_messages();
        
        echo '<div class="error-messages-settings">';
        echo '<p class="description">自定义各种错误提示消息，让用户体验更加友好。可以使用占位符 <code>{min_length}</code>，<code>{max_length}</code>或<code>{baidu_banned_reason}</code>。</p>';
        
        echo '<table class="form-table widefat">';
        
        // 字数过多消息
        echo '<tr>';
        echo '<th scope="row"><label for="error_too_long">字数过多提示</label></th>';
        echo '<td>';
        echo '<textarea name="baby_wp_comment_filter_options[error_messages][too_long]" id="error_too_long" rows="2" cols="80" class="large-text">' . esc_textarea($messages['too_long']) . '</textarea>';
        echo '<p class="description">当评论超过最大字数限制时显示的消息</p>';
        echo '</td>';
        echo '</tr>';
        
        // 字数过少消息
        echo '<tr>';
        echo '<th scope="row"><label for="error_too_short">字数过少提示</label></th>';
        echo '<td>';
        echo '<textarea name="baby_wp_comment_filter_options[error_messages][too_short]" id="error_too_short" rows="2" cols="80" class="large-text">' . esc_textarea($messages['too_short']) . '</textarea>';
        echo '<p class="description">当评论少于最少字数要求时显示的消息</p>';
        echo '</td>';
        echo '</tr>';
        
        // 无中文字符消息
        echo '<tr>';
        echo '<th scope="row"><label for="error_no_chinese">无中文字符提示</label></th>';
        echo '<td>';
        echo '<textarea name="baby_wp_comment_filter_options[error_messages][no_chinese]" id="error_no_chinese" rows="2" cols="80" class="large-text">' . esc_textarea($messages['no_chinese']) . '</textarea>';
        echo '<p class="description">当评论不包含中文字符时显示的消息</p>';
        echo '</td>';
        echo '</tr>';
        
        // 包含禁止词消息
        echo '<tr>';
        echo '<th scope="row"><label for="error_banned_word">包含禁止词提示</label></th>';
        echo '<td>';
        echo '<textarea name="baby_wp_comment_filter_options[error_messages][banned_word]" id="error_banned_word" rows="2" cols="80" class="large-text">' . esc_textarea($messages['banned_word']) . '</textarea>';
        echo '<p class="description">当评论包含禁止关键词时显示的消息</p>';
        echo '</td>';
        echo '</tr>';

        // 百度审核失败消息
        echo '<tr>';
        echo '<th scope="row"><label for="error_baidu_banned">百度审核失败提示</label></th>';
        echo '<td>';
        echo '<textarea name="baby_wp_comment_filter_options[error_messages][baidu_banned]" id="error_baidu_banned" rows="2" cols="80" class="large-text">' . esc_textarea($messages['baidu_banned']) . '</textarea>';
        echo '<p class="description">当百度审核不通过时显示的消息，可使用 <code>{baidu_banned_reason}</code> 占位符，自动替换为例如“存在营销广告不合格”的不合格原因</p>';
        echo '</td>';
        echo '</tr>';

        echo '</table>';
        
        // 添加重置按钮
        echo '<div style="margin-top: 15px;">';
        echo '<button type="button" id="reset-error-messages" class="button button-secondary">恢复默认消息</button>';
        echo '<p class="description">点击此按钮可以恢复所有错误消息为默认内容</p>';
        echo '</div>';
        
        // 添加JavaScript来处理重置功能
        echo '<script type="text/javascript">
        jQuery(document).ready(function($) {
            $("#reset-error-messages").click(function() {
                if (confirm("确定要恢复所有错误消息为默认内容吗？这将覆盖当前的设置。")) {
                    var defaultMessages = ' . json_encode($default_messages) . ';
                    $.each(defaultMessages, function(key, value) {
                        $("#error_" + key).val(value);
                    });
                }
            });
            
            // 添加实时预览功能
            $("textarea[id^=\'error_\']").on("input", function() {
                var key = $(this).attr("id").replace("error_", "");
                var message = $(this).val();
                var preview = message.replace(/{min_length}/g, "10").replace(/{max_length}/g, "500");
                
                // 显示预览（可选）
                if (preview !== message) {
                    $(this).attr("title", "预览: " + preview);
                } else {
                    $(this).removeAttr("title");
                }
            });
        });
        </script>';
        
        echo '</div>';
    }
    
    /**
     * 错误标题回调
     */
    public function error_titles_callback() {
        // 使用辅助函数获取标题
        $titles = baby_wp_get_error_titles();
        $default_titles = baby_wp_get_default_error_titles();
        
        echo '<div class="error-titles-settings">';
        echo '<p class="description">自定义错误页面的标题，让错误提示更加个性化。</p>';
        
        echo '<table class="form-table widefat">';
        
        // 字数过多标题
        echo '<tr>';
        echo '<th scope="row"><label for="title_too_long">字数过多标题</label></th>';
        echo '<td>';
        echo '<input type="text" name="baby_wp_comment_filter_options[error_titles][too_long]" id="title_too_long" value="' . esc_attr($titles['too_long']) . '" class="regular-text" />';
        echo '<p class="description">当评论超过最大字数限制时显示的错误页面标题</p>';
        echo '</td>';
        echo '</tr>';
        
        // 字数过少标题
        echo '<tr>';
        echo '<th scope="row"><label for="title_too_short">字数过少标题</label></th>';
        echo '<td>';
        echo '<input type="text" name="baby_wp_comment_filter_options[error_titles][too_short]" id="title_too_short" value="' . esc_attr($titles['too_short']) . '" class="regular-text" />';
        echo '<p class="description">当评论少于最少字数要求时显示的错误页面标题</p>';
        echo '</td>';
        echo '</tr>';
        
        // 无中文字符标题
        echo '<tr>';
        echo '<th scope="row"><label for="title_no_chinese">无中文字符标题</label></th>';
        echo '<td>';
        echo '<input type="text" name="baby_wp_comment_filter_options[error_titles][no_chinese]" id="title_no_chinese" value="' . esc_attr($titles['no_chinese']) . '" class="regular-text" />';
        echo '<p class="description">当评论不包含中文字符时显示的错误页面标题</p>';
        echo '</td>';
        echo '</tr>';
        
        // 包含禁止词标题
        echo '<tr>';
        echo '<th scope="row"><label for="title_banned_word">包含禁止词标题</label></th>';
        echo '<td>';
        echo '<input type="text" name="baby_wp_comment_filter_options[error_titles][banned_word]" id="title_banned_word" value="' . esc_attr($titles['banned_word']) . '" class="regular-text" />';
        echo '<p class="description">当评论包含禁止关键词/百度审核不通过时显示的错误页面标题</p>';
        echo '</td>';
        echo '</tr>';


        echo '</table>';
        
        // 添加重置按钮
        echo '<div style="margin-top: 15px;">';
        echo '<button type="button" id="reset-error-titles" class="button button-secondary">恢复默认标题</button>';
        echo '<p class="description">点击此按钮可以恢复所有错误标题为默认内容</p>';
        echo '</div>';
        
        // 添加JavaScript来处理重置功能
        echo '<script type="text/javascript">
        jQuery(document).ready(function($) {
            $("#reset-error-titles").click(function() {
                if (confirm("确定要恢复所有错误标题为默认内容吗？这将覆盖当前的设置。")) {
                    var defaultTitles = ' . json_encode($default_titles) . ';
                    $.each(defaultTitles, function(key, value) {
                        $("#title_" + key).val(value);
                    });
                }
            });
        });
        </script>';
        
        echo '</div>';
    }
    
    /**
     * 管理页面
     */
    public function admin_page() {
        ?>
        <style>
        .error-messages-settings,
        .error-titles-settings {
            background: #f9f9f9;
            border: 1px solid #ddd;
            border-radius: 4px;
            padding: 15px;
            margin: 10px 0;
        }
        .error-messages-settings .form-table th,
        .error-titles-settings .form-table th {
            width: 200px;
            vertical-align: top;
            padding-top: 15px;
        }
        .error-messages-settings .form-table td,
        .error-titles-settings .form-table td {
            padding: 10px 0;
        }
        .error-messages-settings textarea {
            font-family: monospace;
            font-size: 13px;
        }
        .error-titles-settings input[type="text"] {
            font-family: inherit;
            font-size: 14px;
        }
        .baby-wp-help-box {
            background: #e7f3ff;
            border-left: 4px solid #0073aa;
            padding: 15px;
            margin: 20px 0;
        }
        .baby-wp-help-box h3 {
            margin-top: 0;
            color: #0073aa;
        }
        .baby-wp-info-row {
            border: 1px solid #ccd0d4;
            border-radius: 4px;
            padding: 15px;
            margin: 20px 0;
            background: #f9f9f9;
            overflow: hidden;
            clear: both;
        }
        .baby-wp-stats {
            background: #fff;
            border: 1px solid #ddd;
            border-radius: 4px;
            padding: 15px;
            margin: 0;
            width: auto;
            float: left;
            box-sizing: border-box;
            min-width: 300px;
        }
        .baby-wp-requirements {
            background: #fff;
            border: 1px solid #ddd;
            border-radius: 4px;
            padding: 15px;
            margin: 0 0 0 20px;
            width: auto;
            float: left;
            box-sizing: border-box;
            min-width: 300px;
        }
        @media (max-width: 768px) {
            .baby-wp-stats,
            .baby-wp-requirements {
                width: 100%;
                margin: 10px 0;
                float: none;
                min-width: auto;
            }
            .baby-wp-requirements {
                margin: 10px 0 0 0;
            }
        }
        .baby-wp-requirements .form-table th {
            width: 120px;
            font-weight: bold;
            padding: 4px 8px;
            font-size: 13px;
        }
        .baby-wp-requirements .form-table td {
            padding: 4px 8px;
            font-size: 13px;
            line-height: 1.4;
        }
        .baby-wp-requirements .form-table {
            margin: 0;
        }
        .baby-wp-requirements .form-table tr {
            border-bottom: none;
        }
        .baby-wp-requirements .requirements-list p {
            margin: 8px 0;
            line-height: 1.4;
        }
        .baby-wp-requirements .requirements-list p:last-child {
            margin-bottom: 0;
        }
        </style>
        
        <div class="wrap">
            <h1>Baby WP 评论强化拦截插件设置</h1>
            <p>作者：<a href="https://h4ck.org.cn" target="_blank">obaby</a> | 版本：<?php echo BABY_WP_COMMENT_FILTER_VERSION; ?></p>
            
            <form method="post" action="options.php">
                <?php
                settings_fields('baby_wp_comment_filter_settings');
                do_settings_sections('baby-wp-comment-filter');
                submit_button('保存设置', 'primary', 'submit', true, array('id' => 'save-settings'));
                ?>
            </form>
            
            <div class="baby-wp-help-box">
                <h3>💡 使用说明</h3>
                <ul>
                    <li><strong>最少字数：</strong>设置评论的最少字数要求，0表示不限制</li>
                    <li><strong>最多字数：</strong>设置评论的最多字数限制，防止过长评论</li>
                    <li><strong>要求包含中文：</strong>勾选后评论必须包含中文字符，过滤纯英文或数字评论</li>
                    <li><strong>自定义禁止关键词：</strong>每行一个关键词，支持正则表达式（如：<code>/spam/i</code>）</li>
                    <li><strong>使用WordPress关键词：</strong>同时使用WordPress后台"讨论设置"中的禁止关键词</li>
                    <li><strong>错误消息设置：</strong>自定义各种错误提示消息，可以使用占位符 <code>{min_length}</code> ， <code>{max_length}</code>或<code>{baidu_banned_reason}</code></li>
                    <li><strong>错误标题设置：</strong>自定义错误页面的标题，让错误提示更加个性化</li>
                </ul>
            </div>
            
            <div class="baby-wp-info-row">
                <div class="baby-wp-stats">
                    <h3>📊 插件统计信息</h3>
                    <?php
                        // 调用统计函数
                        $stats = baby_wp_get_plugin_stats();
                        echo '<p><strong>总过滤次数：</strong>' . intval($stats['total_filtered']) . '</p>';
                    ?>
                    <h4>基础审核</h4>
                    <?php       
                    echo '<p><strong>字数限制过滤：</strong>' . intval($stats['filtered_by_length']) . '</p>';
                    echo '<p><strong>中文检测过滤：</strong>' . intval($stats['filtered_by_chinese']) . '</p>';
                    echo '<p><strong>关键词过滤：</strong>' . intval($stats['filtered_by_keywords']) . '</p>';
                    ?>
                    <h4>百度审核</h4>
                    <?php
                    echo '<p><strong>状态：</strong>' . 
                        (baby_wp_is_baidu_censor_enabled() ? 
                            '<span style="color: #46b450;">✅ 已启用</span>' : 
                            '<span style="color: #dc3232;">❌ 未配置</span>') . 
                        '</p>';      
                    echo '<p><strong>不合格拒绝 ：</strong>' . intval($stats['filtered_by_BaiDu']) . '</p>';
                    echo '<p><strong>疑似需审核：</strong>' . intval($stats['pending_by_BaiDu']) . '</p>';
                    echo '<p><strong>报错次数：</strong>' . intval($stats['BaiDu_errors']) . '</p>';

                    echo '<p><strong>最后重置时间：</strong>' . date('Y-m-d H:i:s', $stats['last_reset']) . '</p>';
                    ?>
                    <p>
                        <!-- <a href="<?php echo admin_url('options-general.php?page=baby-wp-test'); ?>" class="button">运行功能测试</a>
                        <a href="<?php echo admin_url('options-general.php?page=baby-wp-install-check'); ?>" class="button">环境检查</a> -->
                        <button type="button" id="reset-stats" class="button button-secondary">重置统计信息</button>
                    </p>
                </div>
                
                <div class="baby-wp-requirements">
                <h3>🔧 系统要求信息</h3>
                <?php
                $errors = baby_wp_check_requirements();
                if (empty($errors)) {
                    echo '<div style="color: #46b450; font-weight: bold;">✅ 系统要求检查通过</div>';
                } else {
                    echo '<div style="color: #dc3232; font-weight: bold;">❌ 系统要求检查失败</div>';
                    echo '<ul>';
                    foreach ($errors as $error) {
                        echo '<li style="color: #dc3232;">' . esc_html($error) . '</li>';
                    }
                    echo '</ul>';
                }
                ?>
                <div class="requirements-list">
                    <p><strong>PHP版本：</strong>
                        <strong><?php echo PHP_VERSION; ?></strong>
                        <?php if (version_compare(PHP_VERSION, '7.4', '>=')): ?>
                            <span style="color: #46b450;">✅ 满足要求 (≥7.4)</span>
                        <?php else: ?>
                            <span style="color: #dc3232;">❌ 不满足要求 (需要≥7.4)</span>
                        <?php endif; ?>
                    </p>
                    <p><strong>WordPress版本：</strong>
                        <strong><?php global $wp_version; echo $wp_version; ?></strong>
                        <?php if (version_compare($wp_version, '5.0', '>=')): ?>
                            <span style="color: #46b450;">✅ 满足要求 (≥5.0)</span>
                        <?php else: ?>
                            <span style="color: #dc3232;">❌ 不满足要求 (需要≥5.0)</span>
                        <?php endif; ?>
                    </p>
                    <p><strong>插件版本：</strong><strong><?php echo BABY_WP_COMMENT_FILTER_VERSION; ?></strong></p>
                    <p><strong>测试兼容性：</strong>WordPress 6.8.2</p>
                </div>
                </div>
            </div>
            
            <div class="card">
                <h3>🔧 高级功能</h3>
                <h4>正则表达式示例：</h4>
                <ul>
                    <li><code>/^\d+$/</code> - 匹配纯数字评论</li>
                    <li><code>/(.)\1{3,}/</code> - 匹配重复字符（如：aaaa）</li>
                    <li><code>/https?:\/\/[^\s]+/</code> - 匹配HTTP链接</li>
                    <li><code>/binance\.(com|info)/i</code> - 匹配特定域名（不区分大小写）</li>
                </ul>
                
                <h4>占位符使用：</h4>
                <ul>
                    <li><code>{min_length}</code> - 自动替换为设置的最少字数</li>
                    <li><code>{max_length}</code> - 自动替换为设置的最多字数</li>
                    <li><code>{baidu_banned_reason}</code> - 自动替换为百度审核不合格原因</li>
                </ul>
                
                <h4>错误消息示例：</h4>
                <ul>
                    <li><strong>友好型：</strong>"评论内容需要{min_length}到{max_length}个字哦~"</li>
                    <li><strong>正式型：</strong>"评论长度不符合要求，请控制在{min_length}-{max_length}字之间。"</li>
                    <li><strong>幽默型：</strong>"额，你评论的内容太多啦，最多可以输入{max_length}个字，不要再评论区写论文啊！"</li>
                </ul>
                
                <h4>错误标题示例：</h4>
                <ul>
                    <li><strong>友好型：</strong>"评论出错了 - 网站名称"</li>
                    <li><strong>正式型：</strong>"评论提交失败 - 网站名称"</li>
                    <li><strong>幽默型：</strong>"姐姐我不开心啦！ - obaby@mars"</li>
                    <li><strong>简洁型：</strong>"评论错误"</li>
                </ul>
            </div>
        </div>
        
        <script type="text/javascript">
        jQuery(document).ready(function($) {
            $("#reset-stats").click(function() {
                if (confirm("确定要重置所有统计信息吗？此操作不可恢复。")) {
                    // 发送AJAX请求重置统计信息
                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'baby_wp_reset_stats',
                            nonce: '<?php echo wp_create_nonce('baby_wp_reset_stats'); ?>'
                        },
                        success: function(response) {
                            if (response.success) {
                                alert('统计信息已重置！');
                                location.reload();
                            } else {
                                alert('重置失败：' + response.data);
                            }
                        },
                        error: function() {
                            alert('重置失败，请重试。');
                        }
                    });
                }
            });
        });
        </script>
        <?php
    }
    
    /**
     * AJAX处理重置统计信息
     */
    public function ajax_reset_stats() {
        // 验证nonce（优先级更高）
        if (empty($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'baby_wp_reset_stats')) {
            wp_send_json_error(array('message' => '安全验证失败'));
        }
        
        // 检查权限
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => '权限不足'));
        }
        
        // 重置统计信息
        baby_wp_reset_stats();
        
        // 返回成功响应（使用wp_send_json_success）
        wp_send_json_success(array('message' => '统计信息已重置'));
    }
    
    /**
     * 评论过滤主函数
     */
    public function filter_comment($commentdata) {
        $options = get_option('baby_wp_comment_filter_options', array());
        
        // 如果是管理员，跳过检查
        if (is_admin()) {
            return $commentdata;
        }
        
        $comment_content = $commentdata['comment_content'];
        $comment_author = $commentdata['comment_author']; // 获取用户名

        $comment_length = mb_strlen($comment_content); 
        $comment_author_length = mb_strlen($comment_author); // 获取用户名长度
        
        // 获取错误消息和标题
        $messages = baby_wp_get_error_messages();
        $titles = baby_wp_get_error_titles();
        
        // 检查最少字数
        $min_length = isset($options['min_length']) ? intval($options['min_length']) : 0;
        if ($min_length > 0 && $comment_length < $min_length) {
            baby_wp_update_stats('filtered_by_length');
            $message = baby_wp_format_error_message($messages['too_short'], array('min_length' => $min_length));
            wp_die($message, $titles['too_short'], array('back_link' => true));
        }
        
        // 检查正文最多字数
        $max_length = isset($options['max_length']) ? intval($options['max_length']) : 1800;
        if ($comment_length > $max_length) {
            baby_wp_update_stats('filtered_by_length');
            $message = baby_wp_format_error_message($messages['too_long'], array('max_length' => $max_length));
            wp_die($message, $titles['too_long'], array('back_link' => true));
        }
        
        // 检查评论作者名称长度 
        $author_max_length = 30; // 自定义空间不大暂时写死，比wordpress小很多
        if ($comment_author_length > $author_max_length) {
            baby_wp_update_stats('filtered_by_length');
            $message = baby_wp_format_error_message($messages['name_too_long'], array('max_length' => $max_length));
            wp_die($message, $titles['too_long'], array('back_link' => true));
        }

        // 检查是否要求中文
        $require_chinese = isset($options['require_chinese']) ? $options['require_chinese'] : 1;
        if ($require_chinese && preg_match('/[\x{4e00}-\x{9fa5}]/u', $comment_content) === 0) {
            baby_wp_update_stats('filtered_by_chinese');
            wp_die($messages['no_chinese'], $titles['no_chinese'], array('back_link' => true));
        }
        
        // 检查禁止关键词
        $banned_words = array();
        
        // 添加自定义禁止关键词
        if (isset($options['custom_banned_words']) && !empty($options['custom_banned_words'])) {
            $custom_words = explode("\n", $options['custom_banned_words']);
            $custom_words = array_filter(array_map('trim', $custom_words));
            $banned_words = array_merge($banned_words, $custom_words);
        }
        
        // 添加WordPress设置的禁止关键词
        $use_wp_keywords = isset($options['use_wp_keywords']) ? $options['use_wp_keywords'] : 1;
        if ($use_wp_keywords) {
            $wp_keywords = baby_wp_get_disallowed_comment_keys();
            $banned_words = array_merge($banned_words, $wp_keywords);
        }
        
        // 检查是否包含禁止关键词
        if (!empty($banned_words) && baby_wp_has_banned_word($comment_content, $banned_words)) {
            baby_wp_update_stats('filtered_by_keywords');
            wp_die($messages['banned_word'], $titles['banned_word'], array('back_link' => true));
        }

        // 百度文本审核
        if (baby_wp_is_baidu_censor_enabled()) {
            try {
                $email = $commentdata['comment_author_email'] ?? '';
                $ip = $_SERVER['REMOTE_ADDR'] ?? '';
                $combined_text = $comment_author . "\n" . $comment_content; // 合并用户名和评论内容进行审核
                $result = $this->baidu_censor->check_text($combined_text, $email, $ip);
                
                // 状态处理
                switch ($result['status'] ?? 'error') {
                    case 'rejected': // 不通过
                        baby_wp_update_stats('filtered_by_BaiDu');

                        $message = baby_wp_format_error_message($messages['baidu_banned'], array('baidu_banned_reason' => $result['message']));

                        wp_die($message, $titles['banned_word'], array('back_link' => true));
                        // 最好还是创建单独的可自定义的提示词，并使用相同的调用方法
                        // 但要考虑的事情就很多了，启用百度审核后再给出自定义框?占位符显示拒绝原因？
                        // wp_die(
                        //     $result['message'] ?? __('评论包含不符合规范的内容', 'baby-wp-comment-filter'),
                        //     __('评论审核失败', 'baby-wp-comment-filter'),
                        //     ['back_link' => true, 'response' => 403]
                        // );
                        break;
                        
                    case 'pending': // 待审核
                        baby_wp_update_stats('pending_by_BaiDu');
                        
                        if (isset($result['is_error']) && $result['is_error']) {
                            baby_wp_update_stats('BaiDu_errors');
                            error_log('[BaiDu Censor] API错误: ' . print_r([
                                'time' => current_time('mysql'),
                                'error' => $result['error_info'] ?? $result,
                                'comment_snippet' => substr($comment_content, 0, 100)
                            ], true));
                        }
                        
                        // 使用统一的方法添加钩子
                        $this->add_censor_hook('pending', $result);
                        break;
                        
                    case 'error': // 错误
                        baby_wp_update_stats('BaiDu_errors');
                        error_log('[BaiDu Censor] API严重错误: ' . print_r($result, true));
                        
                        // 使用统一的方法添加钩子
                        $this->add_censor_hook('error', $result);
                        break;
                }
            } catch (Exception $e) {
                // 异常处理
                baby_wp_update_stats('BaiDu_errors');
                
                error_log('[BaiDu Censor] 系统异常: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
                
                // 异常情况下也转为人工审核
                $this->add_censor_hook('error', [
                    'message' => $e->getMessage(),
                    'error_info' => '系统异常: ' . $e->getMessage()
                ]);
            }
        }        

        // 如果通过所有检查，返回评论数据
        return $commentdata;
    }
        
    /**
     * 添加百度审核状态钩子
     */
    private function add_censor_hook($status, $result = null) {
        // 添加钩子让评论进入待审核状态
        add_filter('pre_comment_approved', function($approved) {
            return 0; // 返回0表示待审核
        }, 10, 1);
        
        // 如果需要，可以添加额外的元数据
        add_action('comment_post', function($comment_id) use ($status, $result) {
            update_comment_meta($comment_id, 'baidu_censor_status', $status);
            update_comment_meta($comment_id, 'baidu_censor_timestamp', current_time('mysql'));
            
            if (isset($result['error_info'])) {
                update_comment_meta($comment_id, 'baidu_censor_error', $result['error_info']);
            }
            if (isset($result['message'])) {
                update_comment_meta($comment_id, 'baidu_censor_message', $result['message']);
            }
        });
    }
}

/**
 * 检查系统要求
 */
function baby_wp_check_requirements() {
    $errors = array();
    
    // 检查PHP版本
    if (version_compare(PHP_VERSION, '7.4', '<')) {
        $errors[] = sprintf(
            'Baby WP 评论强化拦截插件需要 PHP 7.4 或更高版本。当前版本：%s',
            PHP_VERSION
        );
    }
    
    // 检查WordPress版本
    global $wp_version;
    if (version_compare($wp_version, '5.0', '<')) {
        $errors[] = sprintf(
            'Baby WP 评论强化拦截插件需要 WordPress 5.0 或更高版本。当前版本：%s',
            $wp_version
        );
    }
    
    return $errors;
}

/**
 * 显示版本要求错误信息
 */
function baby_wp_show_version_error() {
    $errors = baby_wp_check_requirements();
    if (!empty($errors)) {
        $message = '<div class="error"><p><strong>Baby WP 评论强化拦截插件无法激活：</strong></p><ul>';
        foreach ($errors as $error) {
            $message .= '<li>' . esc_html($error) . '</li>';
        }
        $message .= '</ul></div>';
        
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die($message, '插件激活失败', array('back_link' => true));
    }
}

// 注册插件激活和停用钩子（必须在类实例化之前）
register_activation_hook(__FILE__, function() {
    // 首先检查系统要求
    baby_wp_show_version_error();
    
    // 设置默认选项
    $default_options = array(
        'min_length' => 0,
        'max_length' => 1800,
        'require_chinese' => 1,
        'custom_banned_words' => '',
        'use_wp_keywords' => 1,
        'error_messages' => array(
            'too_long' => '额，你评论的内容太多啦，最多可以输入{max_length}个字，不要再评论区写论文啊！',
            'too_short' => '评论内容太短了，至少需要{min_length}个字哦！',
            'no_chinese' => '不要乱发哦，让姐姐我不开心就不好了嘛！(评论禁止纯英文字符、数字内容)',
            'banned_word' => '不要乱发哦，让姐姐我不开心就不好了嘛！(你tmd别发广告了ok？你是傻逼吗？！)',
            'baidu_banned' => '检测到：{baidu_banned_reason}，请修改后再提交哦！'// 新增百度审核错误消息
        ),
        'error_titles' => array(
            'too_long' => '宝贝，出错了哦 - obaby@mars',
            'too_short' => '宝贝，出错了哦 - obaby@mars',
            'no_chinese' => '姐姐我不开心啦！ - obaby@mars',
            'banned_word' => '姐姐我不开心啦！ - obaby@mars',
            // 'baidu_banned' => '内容审核不通过 - obaby@mars' // 百度审核错误标题就不单独设置了
        )
    );
    
    add_option('baby_wp_comment_filter_options', $default_options);
    add_option('baby_wp_baidu_textcensor', [
        'app_id' => '',
        'api_key' => '',
        'secret_key' => ''
    ]);    

});

register_deactivation_hook(__FILE__, function() {
    // 清理工作（如果需要）

});

// 初始化插件
Baby_WP_Comment_Filter::get_instance();
