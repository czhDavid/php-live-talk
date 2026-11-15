<?php

declare(strict_types=1);

namespace App\Controller;

use App\Form\ChatSubmission;
use App\Form\ChatType;
use App\Shopping\ChatTurn;
use App\Shopping\ConversationExpiredException;
use App\Shopping\ConversationOfAnotherCustomerException;
use App\Shopping\Customer\Customer;
use App\Shopping\Customer\CustomerMemoryProvider;
use App\Shopping\Customer\CustomerRepository;
use App\Shopping\Customer\UnknownCustomerException;
use App\Shopping\ShoppingAssistant;
use App\Shopping\ShoppingAssistantException;
use App\Shopping\Web\SessionConversations;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ShopController extends AbstractController
{
    /** One-click prompts for a hands-free demo. */
    public const array SUGGESTED_PROMPTS = ['Pick me a new t-shirt', 'Something brighter?', 'How many are left in my size?'];

    public function __construct(
        private readonly ShoppingAssistant $assistant,
        private readonly CustomerRepository $customers,
        private readonly CustomerMemoryProvider $memory,
        private readonly SessionConversations $conversations,
    ) {
    }

    #[Route('/shop', name: 'app_shop_index', methods: ['GET'])]
    public function index(): RedirectResponse
    {
        return $this->redirectToRoute('app_shop', ['customer' => $this->customers->all()[0]->id]);
    }

    #[Route('/shop/{customer}', name: 'app_shop', methods: ['GET', 'POST'])]
    public function chat(Request $request, string $customer): Response
    {
        $current = $this->customerOr404($customer);
        $submission = new ChatSubmission();
        $form = $this->createForm(ChatType::class, $submission, [
            'action' => $this->generateUrl('app_shop', ['customer' => $customer]),
            'suggested_prompts' => self::SUGGESTED_PROMPTS,
        ]);
        $form->handleRequest($request);

        $error = null;
        $status = Response::HTTP_OK;
        if ($form->isSubmitted() && $form->isValid()) {
            $message = trim((string) $submission->message);
            try {
                $turn = $this->send($customer, $message);
                $this->conversations->record($customer, $message, $turn);

                return $this->redirectToRoute('app_shop', ['customer' => $customer]);
            } catch (ShoppingAssistantException $e) {
                [$error, $status] = [$e->getMessage(), Response::HTTP_BAD_GATEWAY];
            } catch (ConversationOfAnotherCustomerException $e) {
                $this->conversations->clear($customer);
                [$error, $status] = [$e->getMessage().' Start a new conversation.', Response::HTTP_CONFLICT];
            }
        }

        return $this->render('shop/index.html.twig', [
            'form' => $form,
            'customer' => $current,
            'customers' => $this->customers->all(),
            'memory' => $this->memory->memoryOf($current),
            'exchanges' => $this->conversations->exchangesOf($customer),
            'conversation_id' => $this->conversations->conversationIdOf($customer),
            'error' => $error,
        ], new Response(status: $status));
    }

    #[Route('/shop/{customer}/new', name: 'app_shop_new', methods: ['POST'])]
    public function newConversation(string $customer): RedirectResponse
    {
        $this->customerOr404($customer);
        $this->conversations->clear($customer);

        return $this->redirectToRoute('app_shop', ['customer' => $customer]);
    }

    /**
     * Continues the customer's conversation, or starts a new one when the message store no longer holds it
     * (the page would otherwise show turns the model has forgotten).
     */
    private function send(string $customer, string $message): ChatTurn
    {
        try {
            return $this->assistant->chat($customer, $message, $this->conversations->conversationIdOf($customer));
        } catch (ConversationExpiredException) {
            $this->conversations->clear($customer);
            $this->addFlash('notice', 'Your earlier conversation expired, so this message started a new one.');

            return $this->assistant->chat($customer, $message);
        }
    }

    private function customerOr404(string $id): Customer
    {
        try {
            return $this->customers->get($id);
        } catch (UnknownCustomerException $e) {
            throw $this->createNotFoundException($e->getMessage(), $e);
        }
    }
}
