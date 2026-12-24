<?php
/**
 * Campo NIF/CIF/NIE en la página de pago del pedido.
 *
 * El checkout no es el único camino hasta un pedido pagado. WooCommerce 11.4 abre la tienda
 * a los asistentes de IA por el UCP: el asistente monta el carrito y completa la sesión de
 * compra, pero no paga. WooCommerce crea el pedido en `pending` y le devuelve
 * `get_checkout_payment_url()` para que lo pague el comprador, así que no se ejecuta ni un
 * solo gancho del checkout. Y el asistente tampoco puede aportar el NIF: la ruta recorta la
 * dirección que recibe contra una lista cerrada de nueve claves postales y descarta
 * cualquier otra (ver `apg_nif_es_peticion_ucp()` en includes/clases/pedido.php).
 *
 * Un pedido creado a mano en el Escritorio y enviado al cliente para que lo pague llega a
 * esta misma página por el mismo camino, y tampoco pasaba por ninguna validación:
 * `WC_Form_Handler::pay_action()` no valida direcciones.
 *
 * Por los dos caminos el resultado era el mismo: la tienda acababa facturando sin el NIF
 * aunque lo tuviera configurado como obligatorio. Este archivo cierra el hueco donde se
 * puede cerrar, que es la página de pago: se pide el número antes de cobrar y, si es
 * obligatorio y falta, el pago no se procesa.
 *
 * Lo que este archivo NO hace, a propósito:
 *
 *   - No recalcula impuestos. Un NIF escrito aquí no aplica la exención de IVA: el total
 *     del pedido ya se lo enseñó la tienda al comprador (y, por el UCP, al asistente), y
 *     cambiarlo entre que acepta y paga es peor que no aplicarla. La exención se decide en
 *     el checkout, donde el cliente ve el total antes de aceptarlo.
 *   - No toca el perfil del cliente. El número se guarda en el pedido, que es de donde lo
 *     leen las facturas y los ERP.
 *   - No pide nada en un pedido que ya trae NIF, ni en una tienda que lo haya desactivado
 *     con el filtro `apg_nif_ask_on_pay_page`.
 *
 * @package WC_APG_NIFCIFNIE_Field
 */

// Igual no deberías poder abrirme.
defined( 'ABSPATH' ) || exit;

/**
 * Pide y guarda el NIF/CIF/NIE en la página de pago del pedido.
 */
class APG_Campo_NIF_en_Pago {

	/**
	 * Engancha el campo y su guardado en la página de pago.
	 */
	public function __construct() {
		add_action( 'woocommerce_pay_order_before_submit', array( $this, 'apg_nif_pinta_campo' ) );
		add_action( 'woocommerce_before_pay_action', array( $this, 'apg_nif_guarda_campo' ), 10, 1 );
	}

	/**
	 * Devuelve el pedido que se está pagando, o null.
	 *
	 * Se lee de `$wp->query_vars` igual que lo lee `WC_Form_Handler::pay_action()`, para que
	 * los dos coincidan siempre en qué pedido se está pagando.
	 *
	 * @return \WC_Order|null
	 */
	private function apg_nif_pedido_de_la_pagina() {
		global $wp;

		if ( ! function_exists( 'wc_get_order' ) || ! isset( $wp->query_vars['order-pay'] ) ) {
			return null;
		}

		$pedido = wc_get_order( absint( $wp->query_vars['order-pay'] ) );

		return $pedido instanceof WC_Order ? $pedido : null;
	}

	/**
	 * Devuelve la instancia que resuelve etiquetas, obligatoriedad y validación del campo.
	 *
	 * @return \APG_Campo_NIF_en_Pedido|null
	 */
	private function apg_nif_pedido() {
		$pedido = isset( $GLOBALS['apg_nif_pedido'] ) ? $GLOBALS['apg_nif_pedido'] : null;

		return ( $pedido instanceof APG_Campo_NIF_en_Pedido ) ? $pedido : null;
	}

	/**
	 * Indica si hay que pedir el NIF en la página de pago de este pedido.
	 *
	 * Se pide siempre que falte, sea obligatorio o no, igual que el campo está siempre en el
	 * checkout. Lo que cambia con la obligatoriedad es si el pago se bloquea sin él.
	 *
	 * Hook: `apg_nif_ask_on_pay_page` (para no pedirlo nunca:
	 * add_filter( 'apg_nif_ask_on_pay_page', '__return_false' )).
	 *
	 * @param \WC_Order $pedido Pedido que se está pagando.
	 * @return bool
	 */
	private function apg_nif_hay_que_pedirlo( $pedido ): bool {
		if ( ! $pedido instanceof WC_Order || ! $this->apg_nif_pedido() ) {
			return false;
		}

		if ( '' !== trim( (string) $pedido->get_meta( '_billing_nif', true ) ) ) {
			return false;
		}

		return (bool) apply_filters( 'apg_nif_ask_on_pay_page', true, $pedido );
	}

	/**
	 * Indica si el pago de este pedido debe bloquearse cuando el NIF llega vacío.
	 *
	 * @param \WC_Order $pedido Pedido que se está pagando.
	 * @return bool
	 */
	private function apg_nif_es_obligatorio( $pedido ): bool {
		$clase = $this->apg_nif_pedido();

		return $clase ? $clase->apg_nif_es_requerido_en_pedido( $pedido ) : false;
	}

	/**
	 * Devuelve el NIF enviado en la petición de pago, ya limpio.
	 *
	 * Sólo se lee de una petición que traiga el nonce de pago de WooCommerce, así que nada
	 * de lo que hay aquí se fía de un POST sin verificar.
	 *
	 * @return string Cadena vacía si la petición no trae nonce válido o campo.
	 */
	private function apg_nif_valor_enviado(): string {
		$nonce = '';
		foreach ( array( 'woocommerce-pay-nonce', '_wpnonce' ) as $campo ) {
			if ( isset( $_REQUEST[ $campo ] ) && is_string( $_REQUEST[ $campo ] ) ) {
				$nonce = sanitize_text_field( wp_unslash( $_REQUEST[ $campo ] ) );
				break;
			}
		}

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'woocommerce-pay' ) ) {
			return '';
		}

		if ( ! isset( $_POST['billing_nif'] ) || ! is_string( $_POST['billing_nif'] ) ) {
			return '';
		}

		$nif = sanitize_text_field( wp_unslash( $_POST['billing_nif'] ) );

		// Misma limpieza que en el checkout (mayúsculas, sin espacios ni signos sobrantes).
		return function_exists( 'apg_nif_limpia_numero' ) ? apg_nif_limpia_numero( $nif ) : $nif;
	}

	/**
	 * Pinta el campo justo encima del botón de pagar, con el marcado nativo de WooCommerce.
	 *
	 * Hook: `woocommerce_pay_order_before_submit`.
	 *
	 * @return void
	 */
	public function apg_nif_pinta_campo() {
		$pedido = $this->apg_nif_pedido_de_la_pagina();

		if ( ! $this->apg_nif_hay_que_pedirlo( $pedido ) ) {
			return;
		}

		$clase = $this->apg_nif_pedido();

		woocommerce_form_field(
			'billing_nif',
			array(
				'type'         => 'text',
				'label'        => $clase->nombre_nif,
				'placeholder'  => $clase->placeholder,
				'required'     => $this->apg_nif_es_obligatorio( $pedido ),
				'class'        => array( 'form-row-wide', 'apg-nif-pago' ),
				'autocomplete' => 'off',
			),
			$this->apg_nif_valor_enviado()
		);
	}

	/**
	 * Valida y guarda el número antes de cobrar.
	 *
	 * `woocommerce_before_pay_action` se dispara después de que WooCommerce haya verificado su
	 * propio nonce y el derecho del comprador a pagar este pedido; el nonce se vuelve a
	 * verificar aquí para que la comprobación esté en el mismo sitio que la lectura. Un aviso
	 * de error añadido aquí basta para que no se cobre: `WC_Form_Handler::pay_action()` sólo
	 * llama a `process_payment()` si `wc_notice_count( 'error' )` es cero.
	 *
	 * Hook: `woocommerce_before_pay_action`.
	 *
	 * @param \WC_Order $pedido Pedido que se está pagando.
	 * @return void
	 */
	public function apg_nif_guarda_campo( $pedido ) {
		global $apg_nif_settings;

		if ( ! $this->apg_nif_hay_que_pedirlo( $pedido ) ) {
			return;
		}

		$clase = $this->apg_nif_pedido();
		$nif   = $this->apg_nif_valor_enviado();

		if ( '' === $nif ) {
			if ( $this->apg_nif_es_obligatorio( $pedido ) ) {
				wc_add_notice(
					sprintf(
						/* translators: %s: field label */
						__( '%s is a required field.', 'wc-apg-nifcifnie-field' ),
						'<strong>' . esc_html( wp_strip_all_tags( (string) $clase->nombre_nif ) ) . '</strong>'
					),
					'error'
				);
			}

			return;
		}

		// Mismo criterio de validez que en el checkout, para que un número que allí se acepta
		// no se rechace aquí y al revés. La exención de IVA que calcula de paso no se usa: el
		// total del pedido no se toca en esta página.
		$validar_formato = isset( $apg_nif_settings['validacion'] ) && '1' === $apg_nif_settings['validacion'];
		$validar_eori    = isset( $apg_nif_settings['validacion_eori'] ) && '1' === $apg_nif_settings['validacion_eori'];

		if ( $validar_formato || $validar_eori ) {
			$validacion = $clase->apg_nif_valida_exencion( $nif, (string) $pedido->get_billing_country(), (string) $pedido->get_shipping_country() );

			if ( $validar_formato && ! $validacion['vat_valido'] ) {
				wc_add_notice( $clase->mensaje_error, 'error' );

				return;
			}

			if ( $validar_eori && $validacion['usar_eori'] && ! $validacion['valido_eori'] ) {
				wc_add_notice( $clase->mensaje_eori, 'error' );

				return;
			}
		}

		$pedido->update_meta_data( '_billing_nif', $nif );
		$pedido->add_order_note(
			sprintf(
				/* translators: %s: field label */
				__( '%s filled in by the customer on the order payment page.', 'wc-apg-nifcifnie-field' ),
				wp_strip_all_tags( (string) $clase->nombre_nif )
			)
		);
		$pedido->save();
	}
}
new APG_Campo_NIF_en_Pago();
