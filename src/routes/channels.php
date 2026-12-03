<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('tenant.{tenantId}.property.{propertyId}.tape-chart', \App\Broadcasting\TapeChartChannelAuthorizer::class);
