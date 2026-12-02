<?php
namespace Croc;

class Player
{
    public ?object $conn = null;
    public int $score = 0;
    public int $gain = 0;
    public bool $connected = true;
    public bool $guessed = false;
    public ?int $dcAt = null;

    public function __construct(
        public string $id,
        public string $name,
        public ?int $uid,
        public bool $guest
    ) {}
}
