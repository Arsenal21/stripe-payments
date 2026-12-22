<?php

class ASPVariations {

	var $groups     = array();
	var $variations = array();
	var $prod_id    = false;

	function __construct( $prod_id ) {
		$this->prod_id = $prod_id;
		$this->_get_variations();
	}

	private function _get_variations() {
		$variations_groups = get_post_meta( $this->prod_id, 'asp_variations_groups', true );
		if ( empty( $variations_groups ) ) {
			return false;
		}
		$this->groups = $variations_groups;
		foreach ( $variations_groups as $grp_id => $group ) {
			$variations_names = get_post_meta( $this->prod_id, 'asp_variations_names', true );
			if ( ! empty( $variations_names ) ) {
				$variations_prices_orig                = get_post_meta( $this->prod_id, 'asp_variations_prices', true );
				$variations_prices                     = apply_filters( 'asp_variations_prices_filter', $variations_prices_orig, $this->prod_id );
				$variations_urls                       = get_post_meta( $this->prod_id, 'asp_variations_urls', true );
				$variations_opts                       = get_post_meta( $this->prod_id, 'asp_variations_opts', true );
				$this->variations[ $grp_id ]['names']  = isset( $variations_names[ $grp_id ] ) ? $variations_names[ $grp_id ] : array();
				$this->variations[ $grp_id ]['prices'] = isset( $variations_prices[ $grp_id ] ) ? $variations_prices[ $grp_id ] : array();
				$this->variations[ $grp_id ]['urls']   = isset( $variations_urls[ $grp_id ] ) ? $variations_urls[ $grp_id ] : array();
				$this->variations[ $grp_id ]['opts']   = isset( $variations_opts[ $grp_id ] ) ? $variations_opts[ $grp_id ] : 0;
			}
		}
	}

	/**
	 * Whether the buyer can choose more than one option of a group (checkboxes). Dropdown and radio groups allow one option.
	 */
	public function is_multi_choice_group( $grp_id ) {
		$grp = $this->get_group( $grp_id );
		// get_group() returns false for a missing group and uses '2' for checkboxes, which allow multiple selections.
		return ! empty( $grp ) && '2' === $grp['type'];
	}

	/**
	 * Checks the variation options that the buyer chose and returns them (as get_variation() returns them).
	 *
	 * The choice comes from the browser, so it is only accepted when it could come from the payment popup:
	 * each option exists, each option is chosen once, and a dropdown or radio group has exactly one option.
	 *
	 * @param array $selections List of array( group ID, option ID ).
	 *
	 * @return array|false The chosen options, or false when the choice isn't valid.
	 */
	public function resolve_selections( $selections ) {
		$resolved      = array();
		$chosen_groups = array();
		foreach ( (array) $selections as $selection ) {
			if ( ! is_array( $selection ) || 2 !== count( $selection ) ) {
				return false;
			}
			list( $grp_id, $var_id ) = array_values( $selection );
			if ( ! self::is_id( $grp_id ) || ! self::is_id( $var_id ) ) {
				return false;
			}
			$grp_id = (int) $grp_id;
			$var_id = (int) $var_id;
			$var    = $this->get_variation( $grp_id, $var_id );
			if ( empty( $var ) ) {
				return false;
			}
			$key = $grp_id . '_' . $var_id;
			if ( isset( $resolved[ $key ] ) ) {
				// The same option twice (for example, a negative-priced option repeated to stack its discount).
				return false;
			}
			if ( isset( $chosen_groups[ $grp_id ] ) && ! $this->is_multi_choice_group( $grp_id ) ) {
				return false;
			}
			$chosen_groups[ $grp_id ] = true;
			$resolved[ $key ]         = $var;
		}
		// A required group can be missing entirely from the submitted choices.
		foreach ( $this->variations as $grp_id => $group ) {
			if ( ! isset( $chosen_groups[ $grp_id ] ) && ! $this->is_multi_choice_group( $grp_id ) ) {
				return false;
			}
		}
		return array_values( $resolved );
	}

	/**
	 * Resolve the variation choices submitted before PaymentIntent creation.
	 *
	 * @param string $input Comma-separated group_option pairs, or an empty string for no choices.
	 * @param bool   $uses_group_ids True for pvar_ids (group IDs), false for legacy pvar (group names).
	 * @return array|false Validated options, possibly empty, or false for invalid or missing required choices.
	 */
	public function resolve_popup_selections( $input, $uses_group_ids = false ) {
		if ( ! is_string( $input ) ) {
			return false;
		}
		$selections = array();
		foreach ( '' === $input ? array() : explode( ',', $input ) as $choice ) {
			// Group names may contain underscores.
			$separator = strrpos( $choice, '_' );
			if ( false === $separator ) {
				return false;
			}
			$option = substr( $choice, $separator + 1 );
			$group  = substr( $choice, 0, $separator );
			if ( ! $uses_group_ids ) {
				$group = $this->find_group_id( $group, $option, $selections );
			}
			if ( false === $group ) {
				return false;
			}
			$selections[] = array( $group, $option );
		}
		return $this->resolve_selections( $selections );
	}

	/**
	 * The group ID for a group name that a legacy payment popup sent ("<group name>_<option>" in the create PaymentIntent request).
	 * When two groups have the same name, the first one that the option can still be added to is used.
	 *
	 * @return int|false
	 */
	public function find_group_id( $group_name, $var_id, $selections ) {
		$found = false;
		foreach ( $this->groups as $grp_id => $name ) {
			if ( (string) $name !== (string) $group_name ) {
				continue;
			}
			if ( false === $found ) {
				$found = $grp_id;
			}
			$taken = false;
			foreach ( $selections as $selection ) {
				if ( (int) $selection[0] === (int) $grp_id && ( (int) $selection[1] === (int) $var_id || ! $this->is_multi_choice_group( $grp_id ) ) ) {
					$taken = true;
					break;
				}
			}
			if ( ! $taken ) {
				return $grp_id;
			}
		}
		return $found;
	}

	private static function is_id( $value ) {
		return ( is_int( $value ) && $value >= 0 ) || ( is_string( $value ) && 1 === preg_match( '/^\d+$/', $value ) );
	}

	public function get_variation( $grp_id, $var_id ) {

		if ( empty( $this->variations[ $grp_id ] ) ) {
			return false;
		}
		if ( empty( $this->variations[ $grp_id ]['names'][ $var_id ] ) ) {
			return false;
		}
		$var = array(
			'grp_id'     => $grp_id,
			'id'         => $var_id,
			'group_name' => $this->groups[ $grp_id ],
			'name'       => $this->variations[ $grp_id ]['names'][ $var_id ],
			'price'      => isset( $this->variations[ $grp_id ]['prices'][ $var_id ] ) ? $this->variations[ $grp_id ]['prices'][ $var_id ] : 0,
			'url'        => isset( $this->variations[ $grp_id ]['urls'][ $var_id ] ) ? $this->variations[ $grp_id ]['urls'][ $var_id ] : '',
			'opts'       => isset( $this->variations[ $grp_id ]['opts'][ $var_id ] ) ? $this->variations[ $grp_id ]['opts'][ $var_id ] : array(),
		);
		return $var;
	}

	public function get_group( $grp_id ) {
		if ( empty( $this->variations[ $grp_id ] ) ) {
			return false;
		}

		// Only the strings '0' and '1' render as dropdowns and radios. Missing metadata defaults
		// to integer 0, which the popup historically rendered as optional checkboxes.
		$type = isset( $this->variations[ $grp_id ]['opts']['type'] ) ? $this->variations[ $grp_id ]['opts']['type'] : $this->variations[ $grp_id ]['opts'];
		$grp = array(
			'id'         => $grp_id,
			'group_name' => $this->groups[ $grp_id ],
			'type'       => in_array( $type, array( '0', '1' ), true ) ? $type : '2',
			'opts'       => isset( $this->variations[ $grp_id ]['opts'] ) ? $this->variations[ $grp_id ]['opts'] : array(),
		);

		return $grp;
	}

}
