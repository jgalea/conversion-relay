<?php

declare( strict_types=1 );

namespace WPConversionHub\Destinations;

final class DeliveryResult {

	private bool $ok;
	private string $message;
	private int $code;
	private bool $retryable;

	private function __construct( bool $ok, string $message, int $code, bool $retryable = true ) {
		$this->ok        = $ok;
		$this->message   = $message;
		$this->code      = $code;
		$this->retryable = $retryable;
	}

	public static function success( string $message = '', int $code = 200 ): self {
		return new self( true, $message, $code );
	}

	public static function failure( string $message, int $code = 0 ): self {
		return new self( false, $message, $code );
	}

	/**
	 * A failure the platform will repeat on every attempt, such as an event it
	 * refused as invalid, so retrying it only spends quota.
	 */
	public static function rejected( string $message, int $code = 0 ): self {
		return new self( false, $message, $code, false );
	}

	public function ok(): bool {
		return $this->ok;
	}

	public function message(): string {
		return $this->message;
	}

	public function code(): int {
		return $this->code;
	}

	public function retryable(): bool {
		return $this->retryable;
	}
}
