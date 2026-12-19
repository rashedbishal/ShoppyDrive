<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use App\Models\Product;
use Illuminate\Support\Str;

/**
 * The closed vocabulary behind every change the Internal AI can make. A
 * message is a command only when each of its words is understood: a verb of
 * the action, a filler word, part of the product's name, one of its real
 * option values, or a quantity. Anything left over ("don't", "did", "XXL",
 * "a dozen") stops the action and makes the assistant ask.
 */
class InternalAiCommand
{
    public const FILLER = [
        'please', 'pls', 'plz', 'kindly', 'the', 'a', 'an', 'my', 'me', 'i', "i'd", 'it', 'this', 'that', 'one', 'ones', 'to', 'in', 'into', 'of',
        'from', 'for', 'and', 'want', 'would', 'like', 'need', 'now', 'also', 'more', 'sir', 'bhai', 'vai', 'apu', 'hey', 'hi', 'hello',
        'amar', 'ami', 'amake', 'ta', 'ti', 'e', 'te', 'er', 'ekhon', 'eta', 'ota', 'oita', 'kore', 'koro', 'korun', 'koren', 'korte', 'chai',
        'din', 'dao', 'den', 'আমি', 'আমার', 'আমাকে', 'এই', 'ওই', 'এটা', 'ওটা', 'এটি', 'টা', 'টি', 'প্লিজ', 'দয়া', 'ভাই', 'এখন', 'চাই',
        'করতে', 'করুন', 'করো', 'করেন', 'করে', 'দিন', 'দাও', 'দেন', 'with', 'thank', 'thanks', 'you', 'ektu', 'একটু', 'dan',
    ];

    private const CART = ['cart', 'basket', 'কার্ট', 'কার্টে'];

    private const WISHLIST = ['wishlist', 'wish', 'list', 'উইশলিস্ট', 'উইশলিস্টে', 'উইশ', 'লিস্ট', 'লিস্টে'];

    private const COUPON = ['coupon', 'coupons', 'promo', 'code', 'voucher', 'discount', 'কুপন', 'কুপনটি', 'কুপনটা', 'কোড', 'প্রোমো', 'order', 'অর্ডার', 'অর্ডারে', 'cart', 'কার্ট', 'কার্টে', 'on'];

    private const ADD_VERBS = ['add', 'put', 'jog', 'rakh', 'rakhun', 'rakho', 'rakhen', 'যোগ', 'রাখুন', 'রাখো', 'রাখ', 'অ্যাড', 'এড'];

    private const REMOVE_VERBS = ['remove', 'delete', 'take', 'bad', 'সরান', 'সরিয়ে', 'সরাও', 'বাদ', 'মুছুন', 'মুছে', 'soran', 'soriye', 'sorao', 'muche'];

    private const REMOVE_EXTRA = ['out', 'ফেলুন', 'ফেলো', 'felen', 'fel', 'koro'];

    private const CANCEL_VERBS = ['cancel', 'batil', 'বাতিল', 'ক্যান্সেল', 'ক্যানসেল'];

    private const ORDER_WORDS = ['order', 'অর্ডার', 'parcel', 'পার্সেল'];

    /**
     * @var array<string, array{verbs: list<string>, words: list<string>}>
     *                                                                     `verbs`: at least one must be present. `words`: also understood.
     */
    private const ACTIONS = [
        'cart_add' => ['verbs' => self::ADD_VERBS, 'words' => [...self::CART, 'size', 'color', 'colour', 'সাইজ', 'রঙ', 'কালার', 'rong']],
        'cart_remove' => ['verbs' => self::REMOVE_VERBS, 'words' => [...self::CART, ...self::REMOVE_EXTRA, 'থেকে', 'theke', 'all', 'সব', 'sob', 'size', 'color', 'colour', 'সাইজ', 'রঙ']],
        'cart_update' => [
            'verbs' => ['change', 'update', 'set', 'make', 'quantity', 'qty', 'পরিমাণ', 'পরিবর্তন', 'বদলান', 'বদলে', 'বদল'],
            'words' => [...self::CART, 'quantity', 'qty', 'পরিমাণ', 'size', 'color', 'colour'],
        ],
        'wishlist_add' => ['verbs' => [...self::ADD_VERBS, 'save'], 'words' => [...self::WISHLIST, 'size', 'color', 'colour']],
        'wishlist_remove' => ['verbs' => self::REMOVE_VERBS, 'words' => [...self::WISHLIST, ...self::REMOVE_EXTRA, 'থেকে', 'theke']],
        'coupon_apply' => [
            'verbs' => ['apply', 'use', 'add', 'যোগ', 'ব্যবহার', 'lagiye', 'lagan', 'lagao', 'lagaun', 'লাগান', 'লাগিয়ে', 'লাগাও', 'korbo', 'করব', 'করবো'],
            'words' => self::COUPON,
        ],
        'coupon_remove' => ['verbs' => [...self::REMOVE_VERBS, ...self::CANCEL_VERBS], 'words' => [...self::COUPON, ...self::REMOVE_EXTRA]],
        'cancel_order' => [
            'verbs' => self::CANCEL_VERBS,
            'words' => [...self::ORDER_WORDS, 'latest', 'last', 'recent', 'pending', 'number', 'no', 'টি', 'নম্বর'],
        ],
        'return_request' => [
            'verbs' => ['return', 'ferot', 'ফেরত', 'রিটার্ন', 'back'],
            'words' => [
                ...self::ORDER_WORDS, 'give', 'send', 'dite', 'দিতে', 'delivered', 'latest', 'last', 'recent', 'theke', 'থেকে', 'item', 'items',
                'product', 'পণ্য', 'only', 'just', 'shudhu', 'শুধু', 'all', 'everything', 'whole', 'সব', 'sob', 'পুরো', 'puro',
            ],
        ],
        'claim_bonus' => ['verbs' => ['claim', 'নিন', 'নিতে'], 'words' => ['daily', 'login', 'bonus', 'ডেইলি', 'লগইন', 'বোনাস', 'today', "today's", 'আজকের']],
    ];

    public function __construct(private readonly InternalAiLanguage $language) {}

    /** @return list<string> Every word that asks for a change. */
    public static function verbs(): array
    {
        return array_values(array_unique(array_merge(...array_values(array_map(fn (array $action): array => $action['verbs'], self::ACTIONS)))));
    }

    public function hasVerb(string $text, string $action): bool
    {
        $verbs = self::ACTIONS[$action]['verbs'];

        // "cart e dao" / "কার্টে দিন": "give" means add only next to the cart.
        if (in_array($action, ['cart_add', 'wishlist_add'], true)
            && InternalAiText::has($text, $action === 'cart_add' ? self::CART : self::WISHLIST)
            && InternalAiText::has($text, ['dao', 'den', 'dan', 'din', 'দিন', 'দাও', 'দেন'])
            && ! InternalAiText::has($text, self::REMOVE_VERBS)) {
            return true;
        }

        return InternalAiText::has($text, $verbs);
    }

    /**
     * The words that are neither vocabulary of the action nor filler.
     *
     * @return list<string>
     */
    public function unexplained(string $text, string $action): array
    {
        $known = [...self::FILLER, ...self::ACTIONS[$action]['verbs'], ...self::ACTIONS[$action]['words']];

        return array_values(array_filter(
            InternalAiText::tokens($text),
            fn (string $token): bool => ! InternalAiText::in($token, $known),
        ));
    }

    /**
     * Splits words into those the product's name or keywords account for and
     * the rest.
     *
     * @param  list<string>  $words
     * @return array{named: int, unknown: list<string>}
     */
    public function against(Product|string $product, array $words): array
    {
        $text = $product instanceof Product ? $product->name.' '.$product->meta_keywords : $product;
        $name = InternalAiText::tokens($this->language->normalize($text));
        $name = [...$name, ...array_map(Str::singular(...), $name)];
        $unknown = [];
        $named = 0;

        foreach ($words as $word) {
            $forms = [];

            foreach (InternalAiText::forms($word) as $form) {
                $forms = [...$forms, ...$this->language->productForms($form)];
            }

            if (array_intersect([...$forms, ...array_map(Str::singular(...), $forms)], $name) !== []) {
                $named++;
            } else {
                $unknown[] = $word;
            }
        }

        return ['named' => $named, 'unknown' => $unknown];
    }
}
