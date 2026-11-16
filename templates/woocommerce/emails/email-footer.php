<?php
/**
 * WooCommerce email footer, replaced by TES Mailer so order emails match the newsletter.
 * Order emails are transactional, so there is no unsubscribe link.
 */

defined( 'ABSPATH' ) || exit;

use TES_Mailer\Templates;
?>
		</div>
	</td>
</tr>
<?php
echo Templates::close( array( 'transactional' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput
