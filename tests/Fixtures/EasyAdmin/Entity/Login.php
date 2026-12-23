<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Secrets under the names they usually have, and three texts whose names only contain one. */
#[ORM\Entity]
#[ORM\Table(name: 'ea_login')]
class Login
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    public int|string|null $id = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
        #[ORM\Column]
        public string $email,
        #[ORM\ManyToOne(cascade: ['persist'])]
        public ApiToken $apiToken = new ApiToken('quicksilver'),
        #[ORM\Column]
        public string $shippingNote = 'Leave it at the porch',
        #[ORM\Column]
        public string $spinner = 'Blue',
        #[ORM\Column]
        public string $hotplate = 'Two rings',
        #[ORM\Column]
        public string $password = 'quicksilver',
        #[ORM\Column]
        public string $pwd = 'quicksilver',
        #[ORM\Column]
        public string $passphrase = 'quicksilver',
        #[ORM\Column]
        public string $credentials = 'quicksilver',
        #[ORM\Column]
        public string $accessKey = 'quicksilver',
        #[ORM\Column]
        public string $recoveryCode = 'quicksilver',
        #[ORM\Column]
        public string $pin = 'quicksilver',
        #[ORM\Column]
        public string $cvv = 'quicksilver',
        #[ORM\Column]
        public string $otp = 'quicksilver',
    ) {}
}
