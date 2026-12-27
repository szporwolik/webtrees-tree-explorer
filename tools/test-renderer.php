<?php

declare(strict_types=1);

// Run with "php tools/test-renderer.php". Use isolated fixtures, no database or webtrees session.
namespace SpTreeExplorer\FamilyNav\Module;

function route(string $name, array $params): string { return '?' . http_build_query($params); }
function view(string $name, array $params): string { return $name; }

namespace Fisharebest\Webtrees;

use SpTreeExplorer\FamilyNav\Module\FamilyTreeRenderer;

if (PHP_SAPI !== 'cli') {
    exit;
}

require __DIR__ . '/../Module/TreeNavigator/FamilyTreeRenderer.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new \RuntimeException($message);
    }
}

class Auth { public static function accessLevel(): int { return 0; } }
class I18N { public static function translate(string $s): string { return $s; } }
class Gedcom { public const BIRTH_EVENTS = [], DEATH_EVENTS = []; }
class Tree { public function name(): string { return 'test'; } }
class Families extends \ArrayObject { public function toArray(): array { return $this->getArrayCopy(); } }

class Registry
{
    public static array $records = [];
    public static function individualFactory(): self { return new self(); }
    public static function familyFactory(): self { return new self(); }
    public function make(string $xref) { return self::$records[$xref] ?? null; }
}

class Record
{
    private string $xref;
    public function __construct(string $xref) { $this->xref = $xref; }
    public function xref(): string { return $this->xref; }
    public function url(): string { return '/' . $this->xref; }
    public function canShow(): bool { return true; }
    public function privatizeGedcom(): string { return ''; }
}

class TestDate
{
    public function julianDay(): int { return 0; }
    public function isOK(): bool { return false; }
}

class Individual extends Record
{
    public array $parents = [];
    public array $families = [];
    public function childFamilies(): array { return $this->parents; }
    public function spouseFamilies(): Families { return new Families($this->families); }
    public function getBirthDate(): TestDate { return new TestDate(); }
    public function getDeathDate(): TestDate { return new TestDate(); }
    public function facts(): array { return []; }
    public function displayImage(): string { return ''; }
    public function fullName(): string { return $this->xref(); }
    public function lifespan(): string { return ''; }
    public function sex(): string { return 'U'; }
    public function isDead(): bool { return false; }
}

class Family extends Record
{
    private Individual $parent;
    private array $children;

    public function __construct(string $xref, Individual $parent, Individual ...$children)
    {
        parent::__construct($xref);
        $this->parent = $parent;
        $this->children = $children;
        $parent->families[] = $this;
        foreach ($children as $child) {
            $child->parents[] = $this;
        }
    }

    public function husband(): Individual { return $this->parent; }
    public function wife() { return null; }
    public function spouse() { return null; }
    public function children(): array { return $this->children; }
}

function renderer(string $xref): FamilyTreeRenderer
{
    global $tree;
    return new FamilyTreeRenderer('test', 'test', $tree, $xref);
}

function graph(string $json): array
{
    $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $ids = array_column($data['nodes'], 'id');
    check(count($ids) === count(array_unique($ids)), 'Duplicate node ID within response');
    $refs = array_merge(array_column($data['edges'], 'from'), array_column($data['edges'], 'to'),
        $data['childRootIds'] ?? [], isset($data['rootId']) ? [$data['rootId']] : []);
    check(array_diff($refs, $ids) === [], 'Dangling edge or root');
    return $data;
}

$tree = new Tree();
$initial = $_SESSION = ['unrelated' => 'preserve me'];
for ($i = 1; $i <= 5443; ++$i) {
    $id = 'I' . $i;
    Registry::$records = [$id => new Individual($id)];
    $data = graph(renderer($id)->navigateTo($id, $tree));
    check($data['rootId'] === 'n0' && $data['nodes'][0]['person']['xref'] === $id, 'Wrong root');
    check($_SESSION === $initial, 'Session changed on navigation');
}

$root = new Individual('R');
$child = new Individual('C');
Registry::$records = [
    'R' => $root,
    'F1' => new Family('F1', new Individual('P'), $root, new Individual('S')),
    'F2' => new Family('F2', $root, $child, new Individual('K')),
    'F3' => new Family('F3', $child, new Individual('G')),
];

$profile = renderer('R');
$profile->setProfileTabOptions(true);
$profile->setGenerationLimits(0, 0);
[, $script] = $profile->buildViewport($root, true);
check(strpos($script, '"rootId":"n0"') !== false && strpos($script, '"type":"lazy"') !== false, 'Profile view');

$full = graph(renderer('R')->navigateTo('R', $tree));
check(count($full['nodes']) === 6 && count($full['edges']) === 5, 'Incomplete chart');
$ids = array_column($full['nodes'], 'id');
for ($i = 0; $i < 2; ++$i) {
    $up = graph(renderer('R')->expandNode('F1', 'R', $tree, 1));
    $downRenderer = renderer('R');
    $downRenderer->setKnownXrefs(['K']);
    $down = graph($downRenderer->expandDescendants('R', 'F2', $tree, -1));
    check(count($up['nodes']) === 2 && count($up['edges']) === 1, 'Expected parent and sibling');
    check(count($down['childRootIds']) === 1 && count($down['nodes']) === 2 &&
        $down['nodes'][1]['type'] === 'lazy', 'Known child filter or generation limit failed');
    if ($i === 0) {
        $otherUp = $up;
        $otherDown = $down;
    }
    foreach ([$up, $down] as $part) {
        $more = array_column($part['nodes'], 'id');
        check(array_intersect($ids, $more) === [], 'Expansion overwrote an existing node');
        $ids = array_merge($ids, $more);
    }
}

// A malformed pedigree can reach the same person twice in the same direction.
$c = new Individual('loop');
Registry::$records = ['loop' => $c];
new Family('cycle', $c, $c);
$cycle = graph(renderer('loop')->navigateTo('loop', $tree));
check(count($cycle['nodes']) === 5, 'Cycle guard failed');
check($_SESSION === $initial, 'Renderer changed the session');
// Pipe the same server responses to Node to exercise the browser merge paths.
if (($argv[1] ?? '') === '--json') {
    echo json_encode(compact('script', 'up', 'down', 'otherUp', 'otherDown', 'full'), JSON_THROW_ON_ERROR);
    exit;
}
echo "Passed: 5443 roots, profile, chart, expansions, known people, cycles and session isolation.\n";
