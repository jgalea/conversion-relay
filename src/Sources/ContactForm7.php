<?php

declare( strict_types=1 );

namespace WPConversionHub\Sources;

use WPConversionHub\Event\EventType;
use WPConversionHub\Hub\ClientQueue;

/** Contact Form 7 form submission source. */
final class ContactForm7 extends AbstractSource {

	public function id(): string {
		return 'cf7';
	}

	public function label(): string {
		return 'Contact Form 7';
	}

	public function is_available(): bool {
		return class_exists( 'WPCF7' );
	}

	public function supported_events(): array {
		return array( EventType::FORM_SUBMISSION );
	}

	public function eid_selectors(): array {
		return array( '.wpcf7-form' );
	}

	protected function hooks(): void {
		add_action( 'wpcf7_mail_sent', array( $this, 'on_sent' ) );
		add_filter( 'wpcf7_feedback_response', array( $this, 'feedback_response' ) );
	}

	/**
	 * CF7 submits over AJAX and the page never reloads, so the browser entries for
	 * the event ride back in CF7's own response instead of waiting in the queue.
	 *
	 * @param mixed $response
	 * @return mixed
	 */
	public function feedback_response( $response ) {
		if ( '' === $this->last_event_id || ! is_array( $response ) ) {
			return $response;
		}
		$events              = ClientQueue::take( $this->last_event_id );
		$this->last_event_id = '';
		if ( ! empty( $events ) ) {
			$response['wpch'] = array( 'events' => $events );
		}
		return $response;
	}

	/**
	 * @param mixed $contact_form
	 */
	public function on_sent( $contact_form ): void {
		if ( ! is_object( $contact_form ) ) {
			return;
		}

		$entity_id = method_exists( $contact_form, 'id' ) ? (string) $contact_form->id() : '';
		$title     = method_exists( $contact_form, 'title' ) ? $contact_form->title() : '';

		$this->emit(
			array(
				'type'      => EventType::FORM_SUBMISSION,
				'entity_id' => '',
				'meta'      => array(
					'form_id'    => $entity_id,
					'form_title' => is_string( $title ) ? $title : '',
				),
			)
		);
	}
}
