<?php
/**
 * Plugin Name: AzureMailer
 * Plugin URI: https://bgng.co.jp/
 * Description: Send WordPress emails via Azure Communication Services (ACS). Replaces wp_mail() with ACS REST API.
 * Version: 1.0.0
 * Author: Beginning Inc.
 * Author URI: https://bgng.co.jp/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: azuremailer
 * Domain Path: /languages
 * Requires at least: 5.9
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'AZUREMAILER_VERSION', '1.0.0' );
define( 'AZUREMAILER_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'AZUREMAILER_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'AZUREMAILER_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Main plugin class.
 */
final class AzureMailer_Plugin {

    /** @var self|null */
    private static $instance = null;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_filter( 'pre_wp_mail', [ $this, 'send_via_acs' ], 10, 2 );

        if ( is_admin() ) {
            add_action( 'admin_menu', [ $this, 'add_settings_page' ] );
            add_action( 'admin_init', [ $this, 'register_settings' ] );
            add_filter( 'plugin_action_links_' . AZUREMAILER_PLUGIN_BASENAME, [ $this, 'add_settings_link' ] );
        }
    }

    /**
     * Get a plugin option.
     */
    private function get_option( $key, $default = '' ) {
        $options = get_option( 'azuremailer_settings', [] );
        return $options[ $key ] ?? $default;
    }

    /**
     * Parse connection string into endpoint and access key.
     */
    private function parse_connection_string( $conn_str ) {
        preg_match( '/endpoint=([^;]+)/i', $conn_str, $ep_match );
        preg_match( '/accesskey=(.+)/i', $conn_str, $key_match );

        if ( ! $ep_match || ! $key_match ) {
            return false;
        }

        return [
            'endpoint'   => rtrim( $ep_match[1], '/' ),
            'access_key' => $key_match[1],
        ];
    }

    /**
     * Generate HMAC-SHA256 authorization header for ACS.
     */
    private function generate_auth_header( $endpoint, $access_key, $path_and_query, $json_body ) {
        $content_hash = base64_encode( hash( 'sha256', $json_body, true ) );
        $date         = gmdate( 'D, d M Y H:i:s T' );
        $host         = wp_parse_url( $endpoint, PHP_URL_HOST );

        $string_to_sign = "POST\n{$path_and_query}\n{$date};{$host};{$content_hash}";
        $signature      = base64_encode( hash_hmac( 'sha256', $string_to_sign, base64_decode( $access_key ), true ) );

        return [
            'Content-Type'        => 'application/json',
            'x-ms-date'           => $date,
            'x-ms-content-sha256' => $content_hash,
            'Authorization'       => "HMAC-SHA256 SignedHeaders=x-ms-date;host;x-ms-content-sha256&Signature={$signature}",
            'host'                => $host,
        ];
    }

    /**
     * Log a message using WordPress debug log if WP_DEBUG_LOG is enabled.
     *
     * @param string $message The message to log.
     */
    private function log( $message ) {
        if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    /**
     * Send email via Azure Communication Services.
     * Hooks into pre_wp_mail to replace default WordPress mail.
     */
    public function send_via_acs( $null, $atts ) {
        $conn_str       = $this->get_option( 'connection_string' );
        $sender_address = $this->get_option( 'sender_address' );

        if ( empty( $conn_str ) || empty( $sender_address ) ) {
            return null; // Fall back to default wp_mail.
        }

        $parsed = $this->parse_connection_string( $conn_str );
        if ( ! $parsed ) {
            return null;
        }

        $to      = $atts['to'];
        $subject = $atts['subject'];
        $message = $atts['message'];
        $headers = $atts['headers'];

        // Parse recipients.
        if ( ! is_array( $to ) ) {
            $to = explode( ',', $to );
        }
        $recipients = array_map( function ( $email ) {
            return [ 'address' => trim( $email ) ];
        }, $to );

        // Parse Reply-To header.
        $reply_to = '';
        if ( is_string( $headers ) && preg_match( '/Reply-To:\s*(.+)/i', $headers, $rt_match ) ) {
            $reply_to = trim( $rt_match[1] );
        } elseif ( is_array( $headers ) ) {
            foreach ( $headers as $header ) {
                if ( preg_match( '/Reply-To:\s*(.+)/i', $header, $rt_match ) ) {
                    $reply_to = trim( $rt_match[1] );
                    break;
                }
            }
        }

        // Parse Content-Type header for HTML email.
        $is_html    = false;
        $header_str = is_array( $headers ) ? implode( "\n", $headers ) : (string) $headers;
        if ( preg_match( '/Content-Type:\s*text\/html/i', $header_str ) ) {
            $is_html = true;
        }

        // Build request body.
        $body = [
            'senderAddress' => $sender_address,
            'recipients'    => [ 'to' => $recipients ],
            'content'       => [
                'subject' => $subject,
            ],
        ];

        if ( $is_html ) {
            $body['content']['html'] = $message;
        } else {
            $body['content']['plainText'] = wp_strip_all_tags( $message );
        }

        if ( $reply_to ) {
            $body['replyTo'] = [ [ 'address' => $reply_to ] ];
        }

        // Send request.
        $path_and_query = '/emails:send?api-version=2023-03-31';
        $url            = $parsed['endpoint'] . $path_and_query;
        $json_body      = wp_json_encode( $body, JSON_UNESCAPED_UNICODE );
        $auth_headers   = $this->generate_auth_header( $parsed['endpoint'], $parsed['access_key'], $path_and_query, $json_body );

        $response = wp_remote_post( $url, [
            'headers' => $auth_headers,
            'body'    => $json_body,
            'timeout' => 30,
        ] );

        if ( is_wp_error( $response ) ) {
            $this->log( sprintf( '[AzureMailer] %s', $response->get_error_message() ) );
            return false;
        }

        $code = wp_remote_retrieve_response_code( $response );
        if ( $code >= 200 && $code < 300 ) {
            return true;
        }

        $this->log( sprintf( '[AzureMailer] HTTP %d: %s', $code, wp_remote_retrieve_body( $response ) ) );
        return false;
    }

    /**
     * Add settings page under WP Settings menu.
     */
    public function add_settings_page() {
        add_options_page(
            __( 'AzureMailer', 'azuremailer' ),
            __( 'AzureMailer', 'azuremailer' ),
            'manage_options',
            'azuremailer',
            [ $this, 'render_settings_page' ]
        );
    }

    /**
     * Register plugin settings.
     */
    public function register_settings() {
        register_setting( 'azuremailer_settings_group', 'azuremailer_settings', [
            'type'              => 'array',
            'sanitize_callback' => [ $this, 'sanitize_settings' ],
        ] );

        add_settings_section(
            'azuremailer_main_section',
            __( 'Azure Communication Services Settings', 'azuremailer' ),
            function () {
                echo '<p>' . esc_html__( 'Enter your Azure Communication Services credentials. You can find these in the Azure Portal under your Communication Services resource → Keys.', 'azuremailer' ) . '</p>';
            },
            'azuremailer'
        );

        add_settings_field(
            'azuremailer_connection_string',
            __( 'Connection String', 'azuremailer' ),
            [ $this, 'render_connection_string_field' ],
            'azuremailer',
            'azuremailer_main_section'
        );

        add_settings_field(
            'azuremailer_sender_address',
            __( 'Sender Email Address', 'azuremailer' ),
            [ $this, 'render_sender_address_field' ],
            'azuremailer',
            'azuremailer_main_section'
        );
    }

    /**
     * Sanitize settings input.
     */
    public function sanitize_settings( $input ) {
        $sanitized = [];

        $sanitized['connection_string'] = sanitize_text_field( $input['connection_string'] ?? '' );
        $sanitized['sender_address']    = sanitize_email( $input['sender_address'] ?? '' );

        // Validate connection string format.
        if ( ! empty( $sanitized['connection_string'] ) ) {
            $parsed = $this->parse_connection_string( $sanitized['connection_string'] );
            if ( ! $parsed ) {
                add_settings_error(
                    'azuremailer_settings',
                    'invalid_connection_string',
                    __( 'Invalid connection string format. It should contain "endpoint=..." and "accesskey=...".', 'azuremailer' )
                );
            }
        }

        return $sanitized;
    }

    /**
     * Render connection string field.
     */
    public function render_connection_string_field() {
        $value = $this->get_option( 'connection_string' );
        printf(
            '<input type="password" id="azuremailer_connection_string" name="azuremailer_settings[connection_string]" value="%s" class="regular-text" autocomplete="off" />',
            esc_attr( $value )
        );
        echo '<p class="description">' . esc_html__( 'Format: endpoint=https://xxx.communication.azure.com/;accesskey=xxx', 'azuremailer' ) . '</p>';
    }

    /**
     * Render sender address field.
     */
    public function render_sender_address_field() {
        $value = $this->get_option( 'sender_address' );
        printf(
            '<input type="email" id="azuremailer_sender_address" name="azuremailer_settings[sender_address]" value="%s" class="regular-text" />',
            esc_attr( $value )
        );
        echo '<p class="description">' . esc_html__( 'The "From" address registered in your ACS Email Domain.', 'azuremailer' ) . '</p>';
    }

    /**
     * Render the settings page.
     */
    public function render_settings_page() {
        ?>
        <div class="wrap">
            <h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
            <form method="post" action="options.php">
                <?php
                settings_fields( 'azuremailer_settings_group' );
                do_settings_sections( 'azuremailer' );
                submit_button();
                ?>
            </form>

            <hr />
            <h2><?php esc_html_e( 'Send Test Email', 'azuremailer' ); ?></h2>
            <?php $this->render_test_email_form(); ?>
        </div>
        <?php
    }

    /**
     * Render test email form and handle submission.
     */
    private function render_test_email_form() {
        if ( isset( $_POST['azuremailer_test_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['azuremailer_test_nonce'] ) ), 'azuremailer_send_test' ) ) {
            $test_to = isset( $_POST['azuremailer_test_to'] ) ? sanitize_email( wp_unslash( $_POST['azuremailer_test_to'] ) ) : '';
            if ( $test_to ) {
                $result = wp_mail(
                    $test_to,
                    __( '[AzureMailer] Test Email', 'azuremailer' ),
                    __( 'This is a test email sent via Azure Communication Services.', 'azuremailer' )
                );
                if ( $result ) {
                    echo '<div class="notice notice-success"><p>' . esc_html__( 'Test email sent successfully!', 'azuremailer' ) . '</p></div>';
                } else {
                    echo '<div class="notice notice-error"><p>' . esc_html__( 'Failed to send test email. Check the error log for details.', 'azuremailer' ) . '</p></div>';
                }
            }
        }
        ?>
        <form method="post">
            <?php wp_nonce_field( 'azuremailer_send_test', 'azuremailer_test_nonce' ); ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="azuremailer_test_to"><?php esc_html_e( 'Recipient', 'azuremailer' ); ?></label></th>
                    <td>
                        <input type="email" id="azuremailer_test_to" name="azuremailer_test_to" value="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" class="regular-text" />
                    </td>
                </tr>
            </table>
            <?php submit_button( __( 'Send Test Email', 'azuremailer' ), 'secondary' ); ?>
        </form>
        <?php
    }

    /**
     * Add settings link to plugins page.
     */
    public function add_settings_link( $links ) {
        $settings_link = sprintf(
            '<a href="%s">%s</a>',
            admin_url( 'options-general.php?page=azuremailer' ),
            __( 'Settings', 'azuremailer' )
        );
        array_unshift( $links, $settings_link );
        return $links;
    }
}

AzureMailer_Plugin::instance();
