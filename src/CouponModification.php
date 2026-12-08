<?php

namespace Coupon;

use SilverStripe\Core\Convert;
use SilverStripe\Forms\FieldList;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\ManyManyList;
use SilverStripe\Security\Security;
use SwipeStripe\Customer\Customer;
use SwipeStripe\Order\Modification;

class CouponModification extends Modification {

	private static $table_name = 'CouponModification';

	private static $has_one = array(
		'Coupon' => Coupon::class
	);

	private static $defaults = array(
		'SubTotalModifier' => false,
		'SortOrder' => 200
	);

	public function add($order, $value = null) 
	{
		//Get valid coupon for this order
		$code = Convert::raw2sql($value ?? $order->CouponCode);
		
		$coupon = $this->getValidCouponOrFail($order, $code);

		if (empty($coupon)) {
			return;
		}

		//Generate the Modification
		$mod = CouponModification::create();
		$mod->Price = $coupon->Amount($order)->getAmount();
		$mod->Currency = $coupon->Currency;
		$mod->Description = $coupon->Label();
		$mod->OrderID = $order->ID;
		$mod->Value = $coupon->ID;
		$mod->CouponID = $coupon->ID;
		$mod->write();
		
	}

	public function getValidCouponOrFail($order, $code): ?Coupon
	{
		$date = date('Y-m-d');

		$coupon = Coupon::get()
			->filter('Code', $code)
			->filter('Expiry:GreaterThanOrEqual', $date)
			->filter('MinimumSpend:LessThanOrEqual', $order->CartTotalPrice()->getAmount())
			->first();

		if (empty($coupon) || !$coupon->exists()) {
			return null;
		}

		if ($coupon->MaxCustomerUses > 0) {
			$orderIds = [];
			
			if (Customer::currentUser()) {
				$orderIds = Customer::currentUser()->Orders()
					->filter('PaymentStatus', 'Paid')
					->column('ID');
			}

			// This module only knows a customer by their login. A site that can recognise the same customer some
			// other way, such as by the email a guest gives at checkout, adds the IDs of their other paid orders:
			// updateCouponCustomerOrderIDs(array &$orderIds, Coupon $coupon) on an extension of the order.
			$order->extend('updateCouponCustomerOrderIDs', $orderIds, $coupon);

			// Never the order being checked: a cart with nothing left to pay already reads as paid, and when the
			// coupon is on it (this isn't only called from add()) it would count as an earlier use of itself.
			$orderIds = array_diff($orderIds, [$order->ID]);

			$count = 0;
			if (count($orderIds)) {
				$count = CouponModification::get()
					->filter('OrderID', $orderIds)
					->filter('CouponID', $coupon->ID)
					->count();
			}

			if ($count >= $coupon->MaxCustomerUses) {
				return null;
			}
		}

		return $coupon;
	}

	public function getFormFields() 
	{
		$fields = new FieldList();	

		$coupon = $this->Coupon();
		if ($coupon && $coupon->exists()) {

			$field = CouponModifierField::create($this, $coupon->Label(), $coupon->Code)
				->setAmount($coupon->Price($this->Order()));

			$fields->push($field);
		}

		return $fields;
	}
}
