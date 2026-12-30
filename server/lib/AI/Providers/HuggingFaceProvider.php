<?php
// server/lib/AI/Providers/HuggingFaceProvider.php

require_once __DIR__ . '/../AIProvider.php';

class HuggingFaceProvider implements AIProvider
{
    private $apiKey;
    private $imageModel = 'black-forest-labs/FLUX.1-schnell';
    private $textModel = 'mistralai/Mistral-7B-Instruct-v0.2';

    public function __construct()
    {
        if (!defined('HUGGINGFACE_API_KEY')) {
            throw new Exception("Hugging Face API Key missing");
        }
        $this->apiKey = HUGGINGFACE_API_KEY;
        if (defined('HUGGINGFACE_IMAGE_MODEL') && HUGGINGFACE_IMAGE_MODEL) {
            $this->imageModel = HUGGINGFACE_IMAGE_MODEL;
        }
    }

    public function text(array $messages, array $options = [])
    {
        // Simple implementation for chat (HF Inference API is raw, usually needs formatting)
        // For now, we focus on Image Generation logic as requested
        throw new Exception("Text generation via HF not yet implemented fully");
    }

    public function image(string $prompt, array $options = [])
    {
        // New endpoint as of late 2024/2025
        $url = "https://router.huggingface.co/hf-inference/models/" . $this->imageModel;

        $headers = [
            "Authorization: Bearer " . $this->apiKey,
            "Content-Type: application/json"
        ];

        $data = [
            "inputs" => $prompt,
            "options" => [
                "wait_for_model" => true
            ]
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_errno($ch) ? (string) curl_error($ch) : '';
        curl_close($ch);

        if ($curlError !== '') {
            throw new Exception("HF API Request Error [{$this->imageModel}]: $curlError");
        }

        if ($httpCode !== 200) {
            $error = json_decode($response, true);
            throw new Exception("HF API Error ($httpCode) [{$this->imageModel}]: " . ($error['error'] ?? 'Unknown'));
        }

        // HF returns raw binary image data for image models
        $base64 = base64_encode($response);
        return "data:image/jpeg;base64," . $base64;
    }
}
