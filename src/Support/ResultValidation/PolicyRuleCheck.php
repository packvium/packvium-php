<?php
declare(strict_types=1);
namespace Packvium\Support\ResultValidation;

use Packvium\Support\PyFormat;
use Packvium\Validation\ResultIssue;

/** Whether one packed container's contents break a participating policy rule. */
final class PolicyRuleCheck
{
    /**
     * One issue per participating rule the container breaks, in citation order. O(r * m) for
     * r rules and m placements in the container.
     *
     * @param mixed $packed @param list<array<string,mixed>> $rules @param list<ResultIssue> $issues
     */
    public static function check($packed, ContainerSpec $spec, Ordered $items, array $rules, array &$issues): void
    {
        if ($rules === []) {
            return;
        }
        $tagSets = self::tagSets($packed, $items);
        foreach ($rules as $rule) {
            $why = self::brokenBy($rule, $tagSets, $spec->tags);
            if ($why !== null) {
                $issues[] = new ResultIssue(
                    'policy_rule_broken',
                    PyFormat::str(Json::at($packed, 'id')) . ": {$rule['id']}@{$rule['version']}: {$why}"
                );
            }
        }
    }

    /**
     * The tags of each placement's item type; an unknown type carries none.
     *
     * @param mixed $packed @return list<array<string,true>>
     */
    private static function tagSets($packed, Ordered $items): array
    {
        $tagSets = [];
        foreach (Json::items(Json::at($packed, 'placements'), 'placements') as $placement) {
            $spec = $items->get(Json::at($placement, 'item_type'));
            $tagSets[] = $spec === null ? [] : $spec->tags;
        }
        return $tagSets;
    }

    /**
     * Why one container's contents break `$rule`, or null when they keep it.
     *
     * @param array<string,mixed> $rule @param list<array<string,true>> $tagSets @param array<string,true> $containerTags
     */
    private static function brokenBy(array $rule, array $tagSets, array $containerTags): ?string
    {
        if (\array_key_exists('require_container_tag', $rule)) {
            return self::requireContainerTag($rule['require_container_tag'], $tagSets, $containerTags);
        }
        if (\array_key_exists('separate_tags', $rule)) {
            return self::separateTags($rule['separate_tags'], $tagSets);
        }
        return self::limitTagPerContainer($rule['limit_tag_per_container'], $tagSets);
    }

    /**
     * @param array<string,mixed> $form @param list<array<string,true>> $tagSets @param array<string,true> $containerTags
     */
    private static function requireContainerTag(array $form, array $tagSets, array $containerTags): ?string
    {
        $holding = self::count($tagSets, $form['item_tag']);
        if ($holding > 0 && !isset($containerTags[$form['container_tag']])) {
            return "{$holding} item(s) tagged {$form['item_tag']} in a container not tagged {$form['container_tag']}";
        }
        return null;
    }

    /**
     * Two different items, one carrying each tag. An item carrying both is not a pair with itself,
     * which is how the engine's constraint reads it too.
     *
     * @param array<string,mixed> $form @param list<array<string,true>> $tagSets
     */
    private static function separateTags(array $form, array $tagSets): ?string
    {
        $tagged = self::count($tagSets, $form['tag']);
        $fromTagged = self::count($tagSets, $form['from_tag']);
        $both = 0;
        foreach ($tagSets as $tags) {
            if (isset($tags[$form['tag']], $tags[$form['from_tag']])) {
                ++$both;
            }
        }
        if ($tagged * $fromTagged - $both > 0) {
            return "{$form['tag']} shares a container with {$form['from_tag']}";
        }
        return null;
    }

    /**
     * @param array<string,mixed> $form @param list<array<string,true>> $tagSets
     */
    private static function limitTagPerContainer(array $form, array $tagSets): ?string
    {
        $count = self::count($tagSets, $form['tag']);
        if ($count > $form['max']) {
            return "{$count} item(s) tagged {$form['tag']} > max {$form['max']}";
        }
        return null;
    }

    /** @param list<array<string,true>> $tagSets */
    private static function count(array $tagSets, string $tag): int
    {
        $count = 0;
        foreach ($tagSets as $tags) {
            if (isset($tags[$tag])) {
                ++$count;
            }
        }
        return $count;
    }
}
