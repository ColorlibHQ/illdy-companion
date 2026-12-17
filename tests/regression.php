<?php
/**
 * Checks the widgets and the demo importer inside WordPress, with the Illdy theme active.
 *
 *     wp eval-file tests/regression.php
 *
 * It creates pages and replaces the front page and Customizer settings, so it only
 * runs where WP_ENVIRONMENT_TYPE is "local". Use a disposable site.
 */

if ( 'local' !== wp_get_environment_type() ) {
	echo "Refusing to run: WP_ENVIRONMENT_TYPE is not \"local\".\n";
	exit( 1 );
}

$illdy_failed = 0;
$illdy_check  = function ( $label, $ok ) use ( &$illdy_failed ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$illdy_failed += $ok ? 0 : 1;
};

$illdy_user = function ( $role ) {
	return (int) wp_insert_user(
		array(
			'user_login' => 'illdy_test_' . $role . '_' . wp_rand(),
			'user_pass'  => wp_generate_password(),
			'role'       => $role,
		)
	);
};

$illdy_page = function ( $title, $status ) {
	return (int) wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_title'  => $title,
			'post_status' => $status,
		)
	);
};

$illdy_empty_sidebars = function () {
	update_option( 'sidebars_widgets', array( 'wp_inactive_widgets' => array() ) );
	$GLOBALS['_wp_sidebars_widgets'] = array(); // Core keeps the first value it read for the whole request.
};

$admin  = $illdy_user( 'administrator' );
$editor = $illdy_user( 'editor' );

// --- Widget forms: the editor gets exactly the text that was saved.
$fields = array(
	'Illdy_Widget_Parallax'    => 'body_content',
	'Illdy_Widget_Person'      => 'entry',
	'Illdy_Widget_Service'     => 'entry',
	'Illdy_Widget_Testimonial' => 'testimonial',
);
$texts  = array(
	'formatted text'          => '<p>Fish &amp; chips, <em>daily</em></p>',
	'tags written as text'    => 'Use &lt;strong class="illdy-marker"&gt; for bold',
	'a closing textarea tag'  => 'Before </textarea><p class="illdy-marker">after</p>',
	'an entity shown as text' => 'Write &amp;lt; for a bracket',
);

foreach ( $fields as $class => $field ) {
	$widget = new $class();
	$widget->_set( 2 );

	foreach ( $texts as $what => $text ) {
		$saved = $widget->update( array( $field => $text ), array() );

		ob_start();
		$widget->form( $saved );
		$form = ob_get_clean();

		// Reads the markup the way a browser does: a textarea ends at its first closing tag.
		$tags   = new WP_HTML_Tag_Processor( $form );
		$value  = $tags->next_tag( 'TEXTAREA' ) ? $tags->get_modifiable_text() : null;
		$inside = true;
		while ( $tags->next_tag() ) {
			$inside = $inside && ! $tags->has_class( 'illdy-marker' );
		}

		$illdy_check( "$class: the editor gets $what unchanged", $saved[ $field ] === $value && $inside );
	}
}

// --- Project widget: the image address stays inside url().
foreach ( array( 'https://example.com/photo(1).jpg', 'https://example.com/a.jpg);color:red;b(' ) as $image ) {
	$project = new Illdy_Widget_Project();
	$args    = array_fill_keys( array( 'before_widget', 'after_widget', 'before_title', 'after_title' ), '' );

	ob_start();
	$project->widget( $args, $project->update( array( 'image' => $image ), array() ) );
	$tags = new WP_HTML_Tag_Processor( ob_get_clean() );
	$tags->next_tag( 'A' );

	$illdy_check( "Project image address is one CSS string: $image", 'background-image: url("' . $image . '");' === $tags->get_attribute( 'style' ) );
}

// --- Importer: the steps check the permission themselves.
$state = function () {
	return array(
		get_option( 'show_on_front' ),
		get_option( 'page_on_front' ),
		get_option( 'page_for_posts' ),
		get_option( 'sidebars_widgets' ),
		get_option( 'illdy_show_required_actions' ),
		get_theme_mods(),
		wp_count_posts( 'page' )->publish,
	);
};

update_option( 'show_on_front', 'posts' );
update_option( 'page_on_front', 0 );
update_option( 'page_for_posts', 0 );
set_theme_mod( 'illdy_text_logo', 'My own site' );
$illdy_empty_sidebars();
delete_option( 'illdy_show_required_actions' );

foreach ( array( 'a visitor' => 0, 'an Editor' => $editor ) as $who => $id ) {
	wp_set_current_user( $id );

	foreach ( Illdy_Companion_Import_Data::get_import_steps() as $step ) {
		$before = $state();
		$result = Illdy_Companion_Import_Data::$step();
		$illdy_check( "$step does nothing for $who", $state() === $before && 'ok' !== $result );
	}

	$before = $state();
	$result = Illdy_Companion_Import_Data::process_sample_content( Illdy_Companion_Import_Data::get_import_steps() );
	$illdy_check( "process_sample_content does nothing for $who", $state() === $before && 'nok' === $result );
}

// --- Importer: an administrator still gets the demo, and drafts are left alone.
wp_set_current_user( $admin );
update_option( 'show_on_front', 'posts' );
$illdy_empty_sidebars();
foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1 ) ) as $page ) {
	wp_delete_post( $page->ID, true );
}

$draft  = $illdy_page( 'Front Page', 'draft' );
$result = Illdy_Companion_Import_Data::process_sample_content( Illdy_Companion_Import_Data::get_import_steps() );
$front  = (int) get_option( 'page_on_front' );

$illdy_check( 'The import runs for an administrator', 'ok' === $result && 'Illdy' === get_theme_mod( 'illdy_text_logo' ) && ! empty( get_option( 'sidebars_widgets' )['front-page-team-sidebar'] ) );
$illdy_check( 'A draft called "Front Page" does not become the home page', $front !== $draft && 'publish' === get_post_status( $front ) );
$illdy_check( 'The draft is still a draft', 'draft' === get_post_status( $draft ) );

$pages = wp_count_posts( 'page' )->publish;
Illdy_Companion_Import_Data::process_sample_content( array( 'set_static_frontpage' ) );
$illdy_check( 'A second import reuses the same pages', (int) get_option( 'page_on_front' ) === $front && wp_count_posts( 'page' )->publish === $pages );

echo $illdy_failed ? "\n" . (int) $illdy_failed . " failed\n" : "\nAll passed\n";
exit( $illdy_failed ? 1 : 0 );
