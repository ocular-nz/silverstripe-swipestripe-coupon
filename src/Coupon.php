<?php

namespace Coupon;

use SilverStripe\Control\Controller;
use SilverStripe\Control\PjaxResponseNegotiator;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\Debug;
use SilverStripe\Forms\CurrencyField;
use SilverStripe\Forms\DateField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\FormAction;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SilverStripe\Forms\GridField\GridFieldPaginator;
use SilverStripe\Forms\GridField\GridFieldSortableHeader;
use SilverStripe\Forms\GridField\GridFieldToolbarHeader;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\NumericField;
use SilverStripe\Forms\OptionsetField;
use SilverStripe\Forms\Tab;
use SilverStripe\Forms\TabSet;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\Security\PermissionProvider;
use SilverStripe\Security\Security;
use SilverStripe\Model\ArrayData;
use SilverStripe\View\Requirements;
use SwipeStripe\Admin\GridFieldConfig_HasManyRelationEditor;
use SwipeStripe\Admin\ShopAdmin;
use SwipeStripe\Admin\ShopConfig;
use SwipeStripe\Customer\Cart;
use SwipeStripe\Customer\Customer;
use SwipeStripe\Order\Order;
use SwipeStripe\Product\Price;

/**
 * Coupon rates that can be set in {@link SiteConfig}. Several flat rates can be set 
 * for any supported shipping country.
 */
class Coupon extends DataObject implements PermissionProvider
{

	private static $table_name = 'Coupon';

	/**
	 * 
	 * @var Array
	 */
	private static $db = array(
		'Title' => 'Varchar',
		'Code' => 'Varchar',
		'Discount' => 'Decimal(18,2)',
		'Type' => 'Enum("Percentage,Flat")',
		'MinimumSpend' => 'Currency',
		'MaxCustomerUses' => 'Int',
		'Expiry' => 'Date'
	);

	/**
	 * Coupon rates are associated with SiteConfigs.
	 * 
	 * @var unknown_type
	 */
	private static $has_one = array(
		'ShopConfig' => ShopConfig::class
	);

	private static $summary_fields = array(
		'Title' => 'Title',
		'Code' => 'Code',
		'SummaryOfDiscount' => 'Discount',
		'Type' => 'Type',
		'MinimumSpend' => 'Minimum Spend',
		'Expiry' => 'Expiry',
		'UseCount' => 'Uses',
		'LastUsedNice' => 'Last used'
	);

	public function providePermissions()
	{
		return array(
			'EDIT_COUPONS' => 'Edit Coupons',
		);
	}

	public function canEdit($member = null)
	{
		return Permission::check('EDIT_COUPONS');
	}

	public function canView($member = null)
	{
		return true;
	}

	public function canDelete($member = null)
	{
		return Permission::check('EDIT_COUPONS');
	}

	public function canCreate($member = null, $context = [])
	{
		return Permission::check('EDIT_COUPONS');
	}

	/**
	 * Field for editing a {@link Coupon}.
	 * 
	 * @return FieldSet
	 */
	public function getCMSFields()
	{

		$fields = new FieldList(
			$rootTab = new TabSet(
				'Root',
				$tabMain = new Tab(
					'CouponRate',
					TextField::create(name: 'Title', title: _t('Coupon.TITLE', 'Title')),
					TextField::create(name: 'Code',title:  _t('Coupon.CODE', 'Code')),
					OptionsetField::create(name: 'Type', title: _t('Coupon.DISCOUNT_TYPE', 'Discount Type'), source: [
						'Percentage' => 'Percentage',
						'Flat' => 'Flat Amount',
					], default: 'Percentage'),
					NumericField::create(name: 'Discount', title: _t('Coupon.DISCOUNT', 'Coupon discount')),
					CurrencyField::create(name: 'MinimumSpend', title: _t('Coupon.MIN_SPEND', 'Minimum Spend'))
						->setRightTitle('Valid for purchases of at least this amount, not including shipping'),
					NumericField::create(name: 'MaxCustomerUses', title: _t('Coupon.MAX_CUST_USES', 'Maximum Uses Per Customer'))
						->setRightTitle('Leave at 0 for unlimited'),
					DateField::create('Expiry')
				)
			)
		);

		if ($this->exists()) {
			$fields->addFieldsToTab('Root.Usage', [
				LiteralField::create('UsageSummary', '<p class="alert alert-info">' . Convert::raw2xml($this->UsageSummary()) . '</p>'),
				$this->usesGridField(),
			]);
		}

		return $fields;
	}

	/**
	 * Paid orders this coupon was used on, newest first. Carts and unpaid orders carry the coupon too, so they don't
	 * count, and neither do cancelled orders.
	 */
	public function Uses(): DataList
	{
		$orderIDs = CouponModification::get()->filter('CouponID', $this->ID)->column('OrderID');

		return Order::get()
			->filter(['ID' => $orderIDs ?: [0], 'PaymentStatus' => 'Paid'])
			->exclude('Status', 'Cancelled')
			->sort('OrderedOn', 'DESC');
	}

	public function UseCount(): int
	{
		return $this->Uses()->count();
	}

	public function LastUsedNice(): string
	{
		$order = $this->Uses()->first();
		return $order ? $order->dbObject('OrderedOn')->Nice() : '';
	}

	/**
	 * Total taken off the paid orders this coupon was used on
	 */
	public function DiscountGiven(): float
	{
		$orderIDs = $this->Uses()->column('ID');

		return abs((float) CouponModification::get()
			->filter(['CouponID' => $this->ID, 'OrderID' => $orderIDs ?: [0]])
			->sum('Price'));
	}

	public function UsageSummary(): string
	{
		$count = $this->UseCount();
		if (!$count) {
			return 'Not used on any paid orders yet.';
		}

		return sprintf(
			'Used on %d paid %s, $%s off in total. Last used %s.',
			$count,
			$count === 1 ? 'order' : 'orders',
			number_format($this->DiscountGiven(), 2),
			$this->LastUsedNice()
		);
	}

	private function usesGridField(): GridField
	{
		$money = fn ($value) => '$' . number_format((float) $value, 2);

		$config = GridFieldConfig::create()->addComponents(
			GridFieldToolbarHeader::create(),
			GridFieldSortableHeader::create(),
			GridFieldDataColumns::create(),
			GridFieldPaginator::create(50)
		);
		$config->getComponentByType(GridFieldDataColumns::class)
			->setDisplayFields([
				'ID' => 'Order #',
				'OrderedOn' => 'Date',
				'Member.Name' => 'Customer',
				'CouponCode' => 'Code entered',
				'CouponAmount' => 'Discount',
				'TotalPrice' => 'Order total',
			])
			->setFieldFormatting([
				'OrderedOn' => fn ($value, $order) => $order->dbObject('OrderedOn')->Nice(),
				'CouponAmount' => $money,
				// the column, not Order::TotalPrice(), which returns a Price object
				'TotalPrice' => fn ($value, $order) => $money($order->getField('TotalPrice')),
			]);

		return GridField::create('CouponUses', 'Paid orders using this coupon', $this->Uses(), $config);
	}

	/**
	 * Label for using on {@link CouponModifierField}s.
	 * 
	 * @see CouponModifierField
	 * @return String
	 */
	public function Label()
	{
		return $this->Title;
	}

	/**
	 * Summary of the current tax rate
	 * 
	 * @return String
	 */
	public function SummaryOfDiscount()
	{
		return $this->Discount;
	}

	public function Amount($order)
	{

		// TODO: Multi currency

		$shopConfig = ShopConfig::current_shop_config();

		$amount = new Price();
		$amount->setCurrency($shopConfig->BaseCurrency);
		$amount->setSymbol($shopConfig->BaseCurrencySymbol);

		$total = $order->SubTotal()->getAmount();
		$mods = $order->TotalModifications();

		if ($mods && $mods->exists()) foreach ($mods as $mod) {
			if ($mod->ClassName != CouponModification::class) {
				$total += $mod->Amount()->getAmount();
			}
		}

		if ($this->Type === 'Percentage') {
			$amount->setAmount(round(0 - ($total * ($this->Discount / 100)), 2));
		} else {
			$amount->setAmount(round(0 - min($this->Discount, $total)), 2);
		}

		return $amount;
	}

	/**
	 * Display price, can decorate for multiple currency etc.
	 * 
	 * @return Price
	 */
	public function Price($order)
	{

		$amount = $this->Amount($order);
		$this->extend('updatePrice', $amount);
		return $amount;
	}
}

/**
 * So that {@link Coupon}s can be created in {@link SiteConfig}.
 */
class Coupon_Extension extends Extension
{

	/**
	 * Attach {@link Coupon}s to {@link SiteConfig}.
	 * 
	 * @see DataObjectDecorator::extraStatics()
	 */
	private static $has_many = array(
		'Coupons' => Coupon::class
	);
}

class Coupon_Admin extends ShopAdmin
{

	private static $tree_class = ShopConfig::class;

	private static $allowed_actions = array(
		'CouponSettings',
		'CouponSettingsForm',
		'saveCouponSettings'
	);

	private static $url_rule = 'SwipeStripe-Admin-ShopConfig/Coupon';
	private static $url_priority = 100;
	private static $menu_title = 'Shop Coupons';

	private static $url_handlers = array(
		'SwipeStripe-Admin-ShopConfig/Coupon/CouponSettingsForm' => 'CouponSettingsForm',
		'SwipeStripe-Admin-ShopConfig/Coupon' => 'CouponSettings'
	);

	protected function init()
	{
		parent::init();
		$this->modelTab = ShopConfig::class;
	}

	public function Breadcrumbs($unlinked = false)
	{

		$request = $this->getRequest();
		$items = parent::Breadcrumbs($unlinked);

		if ($items->count() > 1) $items->remove($items->pop());

		$items->push(new ArrayData(array(
			'Title' => 'Coupon Settings',
			'Link' => $this->Link(Controller::join_links($this->sanitiseClassName($this->modelTab), 'Coupon'))
		)));

		return $items;
	}

	public function SettingsForm($request = null)
	{
		return $this->CouponSettingsForm();
	}

	public function CouponSettings($request)
	{

		if ($request->isAjax()) {
			$controller = $this;
			$responseNegotiator = new PjaxResponseNegotiator(
				array(
					'CurrentForm' => function () use (&$controller) {
						return $controller->CouponSettingsForm()->forTemplate();
					},
					'Content' => function () use (&$controller) {
						return $controller->renderWith('Includes/ShopAdminSettings_Content');
					},
					'Breadcrumbs' => function () use (&$controller) {
						return $controller->renderWith('SilverStripe/Admin/Includes/CMSBreadcrumbs');
					},
					'default' => function () use (&$controller) {
						return $controller->renderWith($controller->getViewer('show'));
					}
				),
				$this->response
			);
			return $responseNegotiator->respond($this->getRequest());
		}

		return $this->renderWith('SwipeStripe/Admin/ShopAdminSettings');
	}

	public function CouponSettingsForm()
	{

		$shopConfig = ShopConfig::get()->First();

		$fields = new FieldList(
			$rootTab = new TabSet(
				'Root',
				$tabMain = new Tab(
					'Coupon',
					GridField::create(
						'Coupons',
						'Coupons',
						$shopConfig->Coupons(),
						GridFieldConfig_HasManyRelationEditor::create()
					)
				)
			)
		);

		$actions = new FieldList();
		$actions->push(FormAction::create('saveCouponSettings', _t('GridFieldDetailForm.Save', 'Save'))
			->setUseButtonTag(true)
			->addExtraClass('btn-outline-primary font-icon-tick action'));

		$form = new Form(
			$this,
			'EditForm',
			$fields,
			$actions
		);

		$form->setTemplate('Includes/ShopAdminSettings_EditForm');
		$form->setAttribute('data-pjax-fragment', 'CurrentForm');
		$form->addExtraClass('cms-content cms-edit-form center ss-tabset');
		if ($form->Fields()->hasTabset()) $form->Fields()->findOrMakeTab('Root')->setTemplate('SilverStripe/Forms/CMSTabSet');
		$form->setFormAction(Controller::join_links($this->Link($this->sanitiseClassName($this->modelTab)), 'Coupon/CouponSettingsForm'));

		$form->loadDataFrom($shopConfig);

		return $form;
	}

	public function saveCouponSettings($data, $form)
	{

		//Hack for LeftAndMain::getRecord()
		self::$tree_class = ShopConfig::class;

		$config = ShopConfig::get()->First();
		$form->saveInto($config);
		$config->write();
		$form->sessionMessage('Saved Coupon Settings', ValidationResult::TYPE_GOOD);

		$controller = $this;
		$responseNegotiator = new PjaxResponseNegotiator(
			array(
				'CurrentForm' => function () use (&$controller) {
					//return $controller->renderWith('Includes/ShopAdminSettings_Content');
					return $controller->CouponSettingsForm()->forTemplate();
				},
				'Content' => function () use (&$controller) {
					//return $controller->renderWith($controller->getTemplatesWithSuffix('_Content'));
				},
				'Breadcrumbs' => function () use (&$controller) {
					return $controller->renderWith('SilverStripe/Admin/Includes/CMSBreadcrumbs');
				},
				'default' => function () use (&$controller) {
					return $controller->renderWith($controller->getViewer('show'));
				}
			),
			$this->response
		);
		return $responseNegotiator->respond($this->getRequest());
	}

	public function getSnippet()
	{

		if (!$member = Security::getCurrentUser()) return false;
		if (!Permission::check('CMS_ACCESS_' . get_class($this), 'any', $member)) return false;

		return $this->customise(array(
			'Title' => 'Coupon Management',
			'Help' => 'Create coupons',
			'Link' => Controller::join_links($this->Link($this->sanitiseClassName(ShopConfig::class)), 'Coupon'),
			'LinkTitle' => 'Edit coupons'
		))->renderWith('Includes/ShopAdmin_Snippet');
	}
}

class Coupon_OrderExtension extends Extension
{
	/**
	 * Attach {@link Coupon}s to {@link SiteConfig}.
	 * 
	 * @see DataObjectDecorator::extraStatics()
	 */
	private static $db = array(
		'CouponCode' => 'Varchar'
	);
	// returns the percent discount from the coupon applied to the order
	public function CouponDiscountPercent()
	{
		if ($this->getOwner()->CouponCode) {
			$coupon = Coupon::get()->filter('Code', $this->getOwner()->CouponCode)->first();
			return $coupon ? $coupon->Discount : 0;
		} else {
			return 0;
		}
	}

	/**
	 * The amount deducted by the current coupon, expressed as a positive value
	 */
	public function CouponAmount()
	{
		$mod = $this->getOwner()->Modifications()->filter('ClassName', CouponModification::class)->first();
		if (empty($mod)) {
			return 0;
		}
		return abs($mod->Price);
	}

	// applies coupon percent discount to amount to return the value to be subtracted from the amount
	private function ApplyDiscount($amount)
	{
		return $this->CouponDiscountPercent() * 0.01 * $amount;
	}

	// returns a formatted string version of the discount applied to an item of $amount value
	public function CouponDiscountValue($amount)
	{
		return number_format($this->ApplyDiscount($amount), 2, '.', '');
	}

	// returns the new total value of an item worth $amount after coupn discount is applied
	public function CouponDiscountTotal($amount)
	{
		return number_format($amount - $this->ApplyDiscount($amount), 2, '.', '');
	}
}

class Coupon_CheckoutFormExtension extends Extension
{

	public function getCouponFields()
	{
		$fields = new FieldList();
		$fields->push(
			Coupon_Field::create('CouponCode', _t('Coupon.COUPON_CODE_LABEL', 'Enter your coupon code'))
				->setForm($this->owner)
		);
		return $fields;
	}

	/**
	 * The coupon field is rendered outside the form's field list, so allow it in OrderForm::update()
	 */
	public function updateOrderUpdateFields(array &$allowed, $order)
	{
		$allowed[] = 'CouponCode';
	}

	/**
	 * A coupon can stop applying between the customer seeing its discount and submitting the order: it expires, the
	 * cart falls under its minimum spend, or its limit per customer is reached once the site can tell who they are
	 * (see CouponModification::getValidCouponOrFail(); a guest's email may only arrive in this submission). The order
	 * would then be placed at the full price with nothing said, so the submission is refused with a message instead.
	 *
	 * The customer was looking at the discount if the submission carries the coupon's row from the cart table. The
	 * cart can't answer that: a cart update that crosses with the submission may already have taken the coupon off.
	 *
	 * OrderForm::process() calls this before it saves anything. A ValidationException thrown from a form's action is
	 * handled like a failed validation: back to the form, with the message and what the customer typed.
	 */
	public function onBeforeProcess(&$data)
	{
		$code = $data['Modifiers'][CouponModification::class] ?? null;
		if (!$code) {
			return;
		}

		// the order as process() is about to make it: the cart with this submission saved into it. Not written.
		$order = Cart::get_current_order();
		$this->owner->saveInto($order);

		if (CouponModification::create()->getValidCouponOrFail($order, $code)) {
			return;
		}

		throw new ValidationException(ValidationResult::create()->addError(_t(
			'Coupon.NO_LONGER_APPLIES',
			'Sorry, your coupon can no longer be used on this order, so its discount will not be applied. The coupon '
			. 'may have expired, the order may be under its minimum spend, or you may have already used it. Your '
			. 'order has not been placed yet: please check the total, then submit it again.'
		)));
	}
}

class Coupon_Field extends TextField
{

	public function FieldHolder($properties = array())
	{
		Requirements::javascript('swipestripe-coupon/javascript/CouponModifierField.js');
		return $this->renderWith('Includes/CouponField');
	}
}

