<?php

namespace App\Services\Beauty;

use App\Enums\CompanyModule;
use App\Models\Company;
use App\Models\Product;
use App\Services\Company\CompanyModuleService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class BeautyProductCatalog
{
    private const LIST_LIMIT = 5;

    public function __construct(private CompanyModuleService $modules) {}

    public static function explicitlyRequested(string $text): bool
    {
        return (bool) preg_match('/\b(produtos?|cosmeticos?|catalogo|shampoos?|xampus?|condicionador(?:es)?|oleos? capilar(?:es)?|ser(?:um|uns)|vendem|comprar|encomendar|quero levar|vou levar)\b/', self::normalize($text));
    }

    /**
     * @return array{text: string, product_id: ?int, purchase_name: ?string}|null
     */
    public function reply(Company $company, string $text, ?int $lastProductId = null, ?string $opening = null, bool $classified = false): ?array
    {
        $text = self::normalize($text);
        $explicit = self::explicitlyRequested($text);
        $list = $opening !== null || $this->listRequested($text);
        $followUp = $lastProductId !== null && $this->followsSelectedProduct($text);

        if (! $company->isSalon() || ! $this->modules->hasModule($company, CompanyModule::Stock)) {
            return $opening !== null || $classified
                ? $this->answer('Ainda não tenho produtos para mostrar por aqui.')
                : null;
        }

        $catalog = Product::query()->where('company_id', $company->id)
            ->active()->sellable()->where('available_for_beauty_ai', true);
        $items = $list
            ? $this->details($catalog, $company)->limit(self::LIST_LIMIT + 1)->get()
            : $this->findMatches($catalog, $company, $text, $followUp ? $lastProductId : null);

        if ($items->isEmpty()) {
            if ($list) {
                return $this->answer('Ainda não tenho produtos para mostrar por aqui.');
            }
            if ($explicit || $followUp || $classified) {
                return $this->answer($this->searchTerm($text) === ''
                    ? 'Qual produto você quer consultar?'
                    : 'Não encontrei esse produto no catálogo do salão. Você pode tentar outro nome ou falar com a recepção.');
            }

            return null;
        }

        if ($list || $items->count() > 1) {
            return $this->answer($this->listText($items, $opening));
        }

        $product = $items->first();
        if ($this->wantsToBuy($text, $followUp)) {
            $reply = $this->soldOut($product)
                ? "{$product->name} está esgotado. Vou chamar a equipe para conferir outras opções com você."
                : "Vou chamar a equipe do salão pra combinar a compra de {$product->name} com você.";

            return $this->answer($reply, $product, purchase: true);
        }

        $description = mb_substr(Str::squish(strip_tags((string) $product->description)), 0, 400);
        $parts = [$product->name.' — '.$this->price($product).'.', $description, $this->availability($product)];

        return $this->answer(implode("\n", array_filter($parts)), $product);
    }

    /** @return Collection<int, Product> */
    private function findMatches(Builder $catalog, Company $company, string $text, ?int $lastProductId): Collection
    {
        if ($lastProductId !== null) {
            return $this->details($catalog, $company)->whereKey($lastProductId)->get();
        }

        $term = $this->searchTerm($text);
        $singular = str_ends_with($term, 's') ? substr($term, 0, -1) : $term;
        $bestScore = 0;
        $ids = [];
        foreach ((clone $catalog)->select(['id', 'name'])->lazyById(200) as $candidate) {
            $name = self::normalize($candidate->name);
            if ($name === '') {
                continue;
            }
            $score = match (true) {
                $name === $term => 3,
                str_contains(" {$text} ", " {$name} ") => 2,
                strlen($term) >= 3 && (str_contains(" {$name} ", " {$term} ") || str_contains(" {$name} ", " {$singular} ")) => 1,
                default => 0,
            };
            if ($score === 0 || $score < $bestScore) {
                continue;
            }
            if ($score > $bestScore) {
                $ids = [];
                $bestScore = $score;
            }
            if (count($ids) <= self::LIST_LIMIT) {
                $ids[] = $candidate->id;
            }
        }

        return $ids === [] ? collect() : $this->details($catalog, $company)->whereKey($ids)->get();
    }

    private function details(Builder $catalog, Company $company): Builder
    {
        return (clone $catalog)->select(['id', 'name', 'description', 'sale_price', 'tracks_stock'])
            ->with(['inventoryBalance' => fn ($balance) => $balance->select(['product_id', 'quantity_on_hand'])->where('company_id', $company->id)])
            ->withMin('activeVariants', 'price')
            ->orderBy('name')->orderBy('id');
    }

    private function listRequested(string $text): bool
    {
        return (bool) preg_match('/^(?:(?:oi|ola) )?'
            .'(?:(?:quero (?:ver|saber(?: mais)? (?:sobre|dos)|falar sobre|conhecer)|ver|mostrar|mostra|me mostra|quais(?: sao)?|tem|vende(?:m)?|voces (?:vendem|tem)) )?'
            .'(?:(?:os|as|o) )?(?:produtos?|cosmeticos?|catalogo)(?: (?:do salao|disponiveis|a venda|que voces (?:tem|vendem)|voces (?:tem|vendem)))?(?: por favor)?$/', $text);
    }

    private function followsSelectedProduct(string $text): bool
    {
        return (bool) preg_match('/^(?:e )?(?:(?:qual (?:e )?)?(?:o |a )?(?:valor|preco|disponibilidade|quanto (?:custa|fica|sai))(?: del[ea])?'
            .'|(?:ainda )?tem(?: em estoque| disponivel| desse(?: produto)?)?|esta (?:disponivel|em estoque)'
            .'|(?:eu )?(?:(?:quero|queria|gostaria de) )?(?:comprar|encomendar|levar)(?: (?:esse|este|essa|esta|isso|o produto))?'
            .'|(?:quero|vou levar) (?:esse|este|essa|esta|isso))(?: por favor)?$/', $text);
    }

    private function wantsToBuy(string $text, bool $followUp): bool
    {
        return ! preg_match('/\bnao (?:quero |vou |vou querer |posso )?(?:comprar|encomendar|levar)\b/', $text)
            && (preg_match('/\b(?:comprar|encomendar|(?:quero|vou) levar)\b/', $text)
                || ($followUp && preg_match('/\bquero (?:esse|este|essa|esta|isso)\b/', $text)));
    }

    private function searchTerm(string $text): string
    {
        $text = preg_replace('/^(?:(?:oi|ola|bom dia|boa tarde|boa noite|quanto (?:custa|fica|sai|e)|qual (?:e )?|o preco|o valor|me diz|me fala|quanto|voces|voce|tem|vende(?:m)?|gostaria de|quero|queria|vou|levar|comprar|encomendar|quais(?: sao)?|saber (?:sobre|o preco)|ver|produto|de|do|da|dos|das|um|uma|o|a|os|as)\b\s*)+/', '', $text) ?? $text;

        return trim(preg_replace('/\s+(?:voces (?:vendem|tem)|no salao|em estoque|por favor)$/', '', $text) ?? $text);
    }

    private function listText(Collection $items, ?string $opening): string
    {
        $lines = $items->take(self::LIST_LIMIT)
            ->map(fn (Product $product): string => '• '.$product->name.' — '.$this->price($product)
                .($this->soldOut($product) ? ' · Esgotado' : ''));
        $question = $items->count() > self::LIST_LIMIT
            ? 'Quer procurar algum produto? Pode me dizer o nome ou o tipo.'
            : 'Qual produto você quer consultar?';

        return implode("\n\n", [$opening ?? 'Encontrei estes produtos:', $lines->implode("\n"), $question]);
    }

    private function soldOut(Product $product): bool
    {
        return $product->tracks_stock && bccomp($product->getCurrentStockQuantity(), '0', 4) <= 0;
    }

    private function availability(Product $product): string
    {
        return match (true) {
            ! $product->tracks_stock => 'Confirme a disponibilidade com a equipe.',
            $this->soldOut($product) => 'Esgotado no momento.',
            default => 'Disponível no estoque do salão.',
        };
    }

    private function price(Product $product): string
    {
        $variantPrice = $product->active_variants_min_price;
        $price = Money::toCents($variantPrice ?? $product->sale_price);
        if ($price <= 0) {
            return 'preço sob consulta';
        }

        return ($variantPrice === null ? '' : 'a partir de ').Money::formatCents($price);
    }

    /** @return array{text: string, product_id: ?int, purchase_name: ?string} */
    private function answer(string $text, ?Product $product = null, bool $purchase = false): array
    {
        return ['text' => $text, 'product_id' => $product?->id, 'purchase_name' => $purchase ? $product?->name : null];
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }
}
